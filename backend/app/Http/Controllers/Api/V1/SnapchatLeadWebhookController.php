<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Integrations\InboundOutcomes;
use App\Domain\Integrations\RejectedDeliveries;
use App\Http\Controllers\Controller;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\LeadSourceEvent;
use App\Models\WebhookEndpoint;
use App\Services\AuditLogger;
use App\Services\Integrations\LeadPuller;
use App\Services\Integrations\Providers\SnapchatLeadProvider;
use App\Services\Leads\LeadIngestionService;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Snapchat delivers lead-form answers by webhook only: its Marketing API has no call that lists leads. Each form
 * gets one webhook integration (`/v1/lead_gen/integrations/public_webhook`) whose reply carries an HMAC secret; every
 * delivery is signed `HMAC-SHA256(secret, "<t>.<raw body>")`.
 *
 * Registering goes through the workspace's approved ad connection. Receiving needs no session: the URL names a
 * workspace endpoint and the signature proves Snapchat sent it.
 */
class SnapchatLeadWebhookController extends Controller
{
    private const API = 'https://adsapi.snapchat.com/v1';

    private const MAX_SECRETS = 50;

    public function __construct(private TenantContext $context, private LeadIngestionService $ingestion, private AuditLogger $audit) {}

    /** Ask Snapchat to send one form's leads to this workspace's URL. */
    public function register(Request $request)
    {
        $this->authorize('create', Integration::class);
        $data = $request->validate(['form_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/']]);

        $connection = AdConnection::for('snapchat');
        abort_unless($connection?->exists && $connection->setting('via') === 'oauth' && $connection->is_active, 422, 'Connect Snapchat by approving it first.');

        $integration = Integration::query()->where('provider', 'snapchat')->first();
        abort_unless($integration !== null, 422, 'Bring this account\'s lead forms in first.');

        $endpoint = $this->endpoint($integration);
        $url = rtrim((string) config('integrations.app_url'), '/').'/api/v1/integrations/snapchat/webhook/'.$endpoint->key;

        try {
            $reply = Http::withToken((string) app(AdOAuth::class)->accessToken($connection))->acceptJson()->timeout(30)
                ->post(self::API.'/lead_gen/integrations/public_webhook', ['form_id' => $data['form_id'], 'webhook_url' => $url]);
        } catch (Throwable $e) {
            return ApiResponse::error('unreachable', null, 502);
        }

        $secret = $this->secretIn($reply->json());

        if ($reply->failed() || $secret === null) {
            // Never the platform's reply: it carries the secret on success and can echo ours on failure.
            return ApiResponse::error('refused', null, 422);
        }

        $secrets = array_slice(array_values(array_unique(array_merge((array) ($integration->credentials['hmac_secrets'] ?? []), [$secret]))), -self::MAX_SECRETS);
        $integration->forceFill([
            'credentials' => array_merge((array) $integration->credentials, ['hmac_secrets' => $secrets]),
            'status' => Integration::CONNECTED, 'is_active' => true, 'last_error' => null,
        ])->save();
        $this->noteForm($integration, $data['form_id'], ['registered_at' => now()->toIso8601String()]);
        $this->audit->log('integration.snapchat_form_webhook', $request->user(), $integration, ['form_id' => $data['form_id']]);

        // The secret goes back in this one reply and is never readable again (the list below carries none).
        return ApiResponse::success(['ok' => true, 'forms' => count($secrets), 'form_id' => $data['form_id'], 'webhook_url' => $url, 'secret' => $secret]);
    }

    /** The forms this workspace has registered, with how each one is delivering. Never a secret. */
    public function forms()
    {
        $this->authorize('viewAny', Integration::class);
        $integration = Integration::query()->where('provider', 'snapchat')->first();
        $endpoint = $integration ? WebhookEndpoint::query()->where('integration_id', $integration->id)->where('is_active', true)->first() : null;
        $forms = [];

        foreach ((array) ($integration?->config['snapchat_forms'] ?? []) as $id => $meta) {
            $forms[] = [
                'form_id' => (string) $id,
                'registered_at' => $meta['registered_at'] ?? null,
                'last_delivery_at' => $meta['last_delivery_at'] ?? null,
                // Null until a delivery has been counted: shown as a dash, never as zero.
                'received' => isset($meta['received']) ? (int) $meta['received'] : null,
                'failed' => (int) ($meta['failed'] ?? 0),
            ];
        }

        return ApiResponse::success([
            'webhook_url' => $endpoint ? rtrim((string) config('integrations.app_url'), '/').'/api/v1/integrations/snapchat/webhook/'.$endpoint->key : null,
            'forms' => $forms,
        ]);
    }

    /** Public: signed by Snapchat. Anything unproven answers the same 401. */
    public function receive(Request $request, string $key)
    {
        if (strlen($request->getContent()) > (int) config('integrations.webhooks.max_body_bytes')) {
            return ApiResponse::error('Payload too large.', null, 413);
        }

        $endpoint = $this->context->withoutScope(fn () => WebhookEndpoint::with('integration')->where('key', $key)->where('is_active', true)->first());
        $integration = $endpoint?->integration;

        if ($integration === null || (string) ($integration->provider->value ?? $integration->provider) !== 'snapchat') {
            return ApiResponse::error('Invalid signature.', null, 401);
        }

        $problem = $this->signatureProblem($request, (array) ($integration->credentials['hmac_secrets'] ?? []));

        if ($problem !== null) {
            // One answer for every cause, so nothing is learned from it; the board is told which it was.
            $problem === 'stale' ? InboundOutcomes::note($integration, 'stale') : $this->noteRejected($integration, $endpoint);

            return ApiResponse::error('Invalid signature.', null, 401);
        }

        $tenant = $this->context->withoutScope(fn () => $endpoint->tenant()->first());

        if (! $tenant || ! $tenant->is_active) {
            return ApiResponse::error('This endpoint is not active.', null, 403);
        }

        $payload = $request->json()->all();
        $leads = array_is_list($payload) ? $payload : [$payload];

        // Signed by Snapchat but no lead in it (not JSON, or an empty one): nothing arrived, so nothing is stamped as received.
        if (array_filter($leads, 'is_array') === [] || $payload === []) {
            InboundOutcomes::note($integration, 'malformed');

            return ApiResponse::error('Unreadable delivery.', null, 422);
        }
        $provider = app(SnapchatLeadProvider::class);
        $counts = ['created' => 0, 'duplicates' => 0, 'skipped' => 0, 'failed' => 0];

        $perForm = [];

        foreach (array_slice($leads, 0, 100) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $form = is_string($row['form_id'] ?? null) && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $row['form_id']) === 1 ? $row['form_id'] : null;

            try {
                $incoming = $provider->toIncomingLead($row, $integration);

                // Snapchat retries; the same lead id is taken once.
                if (filled($incoming->providerLeadId) && LeadSourceEvent::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('provider', 'snapchat')->where('provider_lead_id', $incoming->providerLeadId)->exists()) {
                    $counts['skipped']++;

                    continue;
                }

                $outcome = $this->ingestion->ingest($tenant, $incoming, $this->historical($row));
                $outcome->isDuplicate() ? $counts['duplicates']++ : ($outcome->wasAccepted() ? $counts['created']++ : $counts['failed']++);
                if ($form !== null) {
                    $key = $outcome->wasAccepted() || $outcome->isDuplicate() ? 'received' : 'failed';
                    $perForm[$form][$key] = ($perForm[$form][$key] ?? 0) + 1;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                $form !== null && $perForm[$form]['failed'] = ($perForm[$form]['failed'] ?? 0) + 1;
                Log::error('snapchat.webhook_ingest_failed', ['endpoint' => $endpoint->uuid, 'exception' => $e::class]);
            }
        }

        if ($counts['skipped'] > 0) {
            InboundOutcomes::note($integration, 'duplicate');
        }

        if ($counts['failed'] > 0) {
            InboundOutcomes::note($integration, 'failed');
        }

        $this->context->withTenant($tenant, function () use ($endpoint, $integration, $counts, $perForm) {
            foreach ($perForm as $form => $n) {
                $this->noteForm($integration, (string) $form, $n, true);
            }

            $endpoint->forceFill(['last_received_at' => now()])->saveQuietly();
            $endpoint->increment('received_count', $counts['created'] + $counts['duplicates']);
            $integration->forceFill(['last_synced_at' => now()])->saveQuietly();
        });

        // A failure is answered 500 so Snapchat retries it; everything else is taken.
        return $counts['failed'] > 0 && $counts['created'] + $counts['duplicates'] + $counts['skipped'] === 0
            ? ApiResponse::error('Could not process this lead.', null, 500)
            : ApiResponse::success($counts);
    }

    /** Per-form delivery figures, kept on the workspace's own integration row (one tenant, never shared). */
    private function noteForm(Integration $integration, string $form, array $add, bool $delivery = false): void
    {
        $integration = $integration->fresh() ?? $integration;
        $config = (array) $integration->config;
        $forms = (array) ($config['snapchat_forms'] ?? []);
        $meta = (array) ($forms[$form] ?? []);

        if ($delivery) {
            // A signed delivery proves the form is ours even when it was registered before this record existed.
            $meta['last_delivery_at'] = now()->toIso8601String();
            $meta['received'] = (int) ($meta['received'] ?? 0) + (int) ($add['received'] ?? 0);
            $meta['failed'] = (int) ($meta['failed'] ?? 0) + (int) ($add['failed'] ?? 0);
        } else {
            $meta = $add + $meta;
        }

        unset($forms[$form]);
        $forms[$form] = $meta;
        $integration->forceFill(['config' => array_merge($config, ['snapchat_forms' => array_slice($forms, -self::MAX_SECRETS, null, true)])])->saveQuietly();
    }

    /** A delivery turned away for its signature: counted on the workspace's own row (see RejectedDeliveries). */
    private function noteRejected(Integration $integration, WebhookEndpoint $endpoint): void
    {
        app(RejectedDeliveries::class)->note($integration);
    }

    private function endpoint(Integration $integration): WebhookEndpoint
    {
        return WebhookEndpoint::query()->where('integration_id', $integration->id)->where('is_active', true)->first()
            ?? WebhookEndpoint::issue($integration->id, 'Snapchat lead forms')[0];
    }

    /**
     * Why a delivery cannot be trusted, or null when it can: `refused` (no signature, wrong secret, a body that is not the
     * one signed) or `stale` (the signature is right but its timestamp is outside the window, which is what a captured
     * delivery sent again looks like). Only a signature that really matches earns the name `stale`.
     *
     * @param  list<string>  $secrets
     */
    private function signatureProblem(Request $request, array $secrets): ?string
    {
        $given = (string) $request->header('Signature', '');
        $stamp = (string) $request->header('t', '');

        // Also the `t=…,v1=…` form some senders pack into one header.
        if ($stamp === '' && preg_match('/t=(\d+).*?v1=([0-9a-f]+)/i', $given, $m) === 1) {
            [, $stamp, $given] = $m;
        }

        if ($given === '' || $stamp === '' || $secrets === [] || ! ctype_digit($stamp)) {
            return 'refused';
        }

        $matches = false;

        foreach ($secrets as $secret) {
            if (is_string($secret) && $secret !== '' && hash_equals(hash_hmac('sha256', $stamp.'.'.$request->getContent(), $secret), strtolower($given))) {
                $matches = true;
                break;
            }
        }

        if (! $matches) {
            return 'refused';
        }

        return $this->freshStamp($stamp) ? null : 'stale';
    }

    /**
     * A signed delivery older than the tolerance is refused, so a captured one cannot be replayed months later. Seconds or
     * milliseconds are both read. Retried deliveries inside the window still pass, and are taken once by the lead id.
     */
    private function freshStamp(string $stamp): bool
    {
        if (! ctype_digit($stamp)) {
            return false;
        }

        $seconds = (int) $stamp > 100_000_000_000 ? intdiv((int) $stamp, 1000) : (int) $stamp;

        return abs(time() - $seconds) <= (int) config('integrations.webhooks.max_age_seconds', 604800);
    }

    private function secretIn(mixed $json): ?string
    {
        foreach (['hmacSecret', 'hmac_secret'] as $name) {
            $found = is_array($json) ? $this->find($json, $name) : null;

            if (is_string($found) && $found !== '') {
                return $found;
            }
        }

        return null;
    }

    private function find(array $data, string $name): mixed
    {
        foreach ($data as $key => $value) {
            if ($key === $name) {
                return $value;
            }

            if (is_array($value) && ($inner = $this->find($value, $name)) !== null) {
                return $inner;
            }
        }

        return null;
    }

    /** An enquiry made long ago is filed as history, never greeted as new. */
    private function historical(array $row): ?CarbonImmutable
    {
        $ms = $row['create_time'] ?? null;

        if (! is_numeric($ms)) {
            return null;
        }

        $at = CarbonImmutable::createFromTimestamp(intdiv((int) $ms, 1000));

        return $at->year >= 2015 && $at->lt(now()->subDays(LeadPuller::HISTORY_AFTER_DAYS)) ? $at->setTimezone(config('app.timezone')) : null;
    }
}
