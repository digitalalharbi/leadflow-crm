<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\IntegrationProvider;
use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\MessageTemplate;
use App\Models\WhatsappEvent;
use App\Models\WhatsappManualReview;
use App\Services\AuditLogger;
use App\Services\Whatsapp\UnknownOutcome;
use App\Services\Whatsapp\WhatsappCloudProvider;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WslaWhatsappProvider;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Connecting a workspace to its own WhatsApp Business account.
 *
 * Secrets go in one direction only. The access token, verify token and app
 * secret are written encrypted and never read back — the screen shows whether
 * each one is set, never what it is. Rotating is how you replace one.
 */
class WhatsappSettingsController extends Controller
{
    /** Stored encrypted; never returned, never logged. */
    private const SECRETS = ['access_token', 'verify_token', 'app_secret', 'wsla_token'];

    public function __construct(
        private WhatsappManager $manager,
        private AuditLogger $audit,
        private TenantContext $context,
    ) {}

    public function show(Request $request)
    {
        $this->authorize('viewAny', Integration::class);

        return ApiResponse::success($this->present($this->manager->integration()));
    }

    /**
     * What the lead screen needs to know, for anyone who can work a lead.
     *
     * Deliberately not the settings payload: a rep has no business reading
     * which credentials are stored, but they do need to know whether the send
     * button sends or hands off to the WhatsApp app.
     */
    public function capability(Request $request)
    {
        $integration = $this->manager->integration();

        return ApiResponse::success([
            'can_send' => $this->manager->canSend($integration),
            'mode' => $this->manager->isLive($integration) ? 'live' : 'mock',
        ]);
    }

    public function update(Request $request)
    {
        $this->authorize('create', Integration::class);

        $data = $request->validate([
            // Which way this workspace reaches WhatsApp: its own Meta app, or WSLA.
            'provider' => ['nullable', 'in:meta,wsla'],
            'wsla_token' => ['nullable', 'string', 'min:16', 'max:2048'],
            'phone_number_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]+$/'],
            'business_account_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]+$/'],
            'access_token' => ['nullable', 'string', 'min:20', 'max:1024'],
            'verify_token' => ['nullable', 'string', 'min:8', 'max:255'],
            'app_secret' => ['nullable', 'string', 'min:16', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        // Who may enter or replace a WSLA token is the platform owner's policy. Locking it never touches a saved token.
        if (filled($data['wsla_token'] ?? null) && config('services.wsla.token_policy') === 'locked') {
            return ApiResponse::error('Entering a WSLA token is paused by the platform. Ask the platform owner.', null, 403);
        }

        /*
         * One transaction around the whole save. Creating the row before
         * validating the number left a rejected first save behind as an orphan
         * integration that reported itself connectable.
         */
        return DB::transaction(function () use ($request, $data) {
            $integration = $this->manager->integration() ?? Integration::create([
                'provider' => IntegrationProvider::Whatsapp,
                'name' => 'WhatsApp Business',
                'status' => Integration::CONFIGURATION_REQUIRED,
                'config' => [],
                'credentials' => [],
                'is_active' => false,
            ]);

            $this->guardPhoneNumberIsNotClaimedElsewhere($data['phone_number_id'] ?? null, $integration);

            $hadToken = filled(($integration->credentials ?? [])['wsla_token'] ?? null);
            $config = $integration->config ?? [];
            foreach (['phone_number_id', 'business_account_id'] as $key) {
                if (array_key_exists($key, $data)) {
                    $config[$key] = $data[$key] ?: null;
                }
            }

            if (filled($data['provider'] ?? null)) {
                $config['provider'] = $data['provider'];
            }

            // A different token or provider is a different connection: what was tested about the old one proves nothing.
            if (filled($data['wsla_token'] ?? null) || filled($data['access_token'] ?? null) || (filled($data['provider'] ?? null) && $data['provider'] !== ($integration->config['provider'] ?? null))) {
                unset($config['connection_tested_at'], $config['receive_tested_at']);
            }

            // A blank secret means "leave it alone", not "erase it" — otherwise
            // saving the form to change a phone number would wipe the token.
            $credentials = $integration->credentials ?? [];
            foreach (self::SECRETS as $key) {
                if (filled($data[$key] ?? null)) {
                    $credentials[$key] = $data[$key];
                }
            }

            if (($config['provider'] ?? null) === 'wsla') {
                // WSLA signs nothing, so the address it posts to is the secret:
                // long, random, and replaceable (rotateWslaWebhook).
                $credentials['wsla_webhook_secret'] ??= Str::random(48);
            } else {
                // A workspace that has never set one still needs a verify token
                // before Meta's handshake can succeed, so give it one it can copy.
                $credentials['verify_token'] ??= Str::random(32);
            }

            $integration->forceFill([
                'config' => $config,
                'credentials' => $credentials,
                'is_active' => $data['is_active'] ?? true,
                'last_error' => null,
            ]);
            $integration->status = $this->manager->isLive($integration)
                ? Integration::CONNECTED
                : Integration::CONFIGURATION_REQUIRED;
            $integration->save();

            if (filled($data['wsla_token'] ?? null)) {
                // That a token was entered or replaced, and by whom: the token itself and even its tail stay out of the trail.
                $this->audit->log('integration.wsla_token_saved', $request->user(), $integration, ['replaced' => $hadToken]);
            }

            // Which keys were set, never their values.
            $this->audit->log('integration.whatsapp_updated', $request->user(), $integration, [
                'fields' => array_keys($data),
            ]);

            return ApiResponse::success($this->present($integration->refresh()), 'Saved.');
        });
    }

    /**
     * A live check that the credentials work, without messaging a customer:
     * read the phone number back from the Graph API.
     */
    public function test(Request $request)
    {
        $this->authorize('create', Integration::class);

        $integration = $this->manager->integration();

        if (! $integration) {
            return ApiResponse::error('WhatsApp is not configured yet.', null, 422);
        }

        if (! $this->manager->isLive($integration)) {
            return ApiResponse::success([
                'ok' => false,
                'mode' => 'mock',
                'detail' => 'Running in demo mode: messages are recorded but not delivered. Add a phone number id and an access token to send for real.',
            ] + $this->present($integration));
        }

        if ($this->manager->usesWsla($integration)) {
            return $this->testWsla($integration);
        }

        $result = app(WhatsappCloudProvider::class)->describeNumber($integration);

        $integration->forceFill([
            'status' => $result['ok'] ? Integration::CONNECTED : Integration::ERROR,
            'last_error' => $result['ok'] ? null : $result['detail'],
            'last_synced_at' => $result['ok'] ? now() : $integration->last_synced_at,
        ])->save();

        return ApiResponse::success($result + $this->present($integration->refresh()));
    }

    /** The WSLA connection test: list the approved templates, message nobody. */
    private function testWsla(Integration $integration)
    {
        $result = app(WslaWhatsappProvider::class)->templates($integration);

        // A token that WSLA refused has already set the status to error; do not
        // overwrite that with the generic path's guess.
        $integration->refresh();

        if ($result['ok']) {
            $integration->forceFill([
                'status' => Integration::CONNECTED,
                'last_error' => null,
                'last_synced_at' => now(),
                'config' => ($integration->config ?? []) + ['connection_tested_at' => now()->toIso8601String()],
            ])->save();
        }

        return ApiResponse::success($result + $this->present($integration->refresh()));
    }

    /**
     * A fresh WSLA webhook address, shown once. The old one stops working the
     * moment this answers, so the new one must be pasted into WSLA straight away.
     */
    public function rotateWslaWebhook(Request $request)
    {
        $this->authorize('create', Integration::class);

        $integration = $this->manager->integration();

        if (! $integration || ! $this->manager->usesWsla($integration)) {
            return ApiResponse::error('WSLA is not connected for this workspace.', null, 422);
        }

        $secret = Str::random(48);
        $integration->forceFill([
            'credentials' => array_merge($integration->credentials ?? [], ['wsla_webhook_secret' => $secret]),
            'config' => array_merge($integration->config ?? [], ['wsla_secret_rotated_at' => now()->toIso8601String()]),
        ])->save();

        // Whatever was captured while the old address was live goes with it: a rotation is what an exposure is answered with.
        WhatsappEvent::query()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->where('integration_id', $integration->id)->delete();

        $this->audit->log('integration.wsla_webhook_rotated', $request->user(), $integration);

        return ApiResponse::success([
            'webhook_url' => url("/api/v1/integrations/wsla/webhook/{$integration->uuid}/{$secret}"),
            'notice' => 'Copy this address into WSLA now — it cannot be shown again.',
        ]);
    }

    /**
     * The templates WSLA lists for this workspace's own connection, each marked with the local message it is registered
     * on and what the provider said when it was last asked to validate it. Names and languages only; a status is shown
     * only when WSLA sent one.
     */
    public function providerTemplates(Request $request)
    {
        $this->authorize('create', Integration::class);

        $integration = $this->manager->integration();

        if (! $integration || ! $this->manager->usesWsla($integration)) {
            return ApiResponse::error('WSLA is not connected for this workspace.', null, 422);
        }

        $result = app(WslaWhatsappProvider::class)->templates($integration);

        $local = MessageTemplate::query()->whereNotNull('meta_template_name')->get(['uuid', 'name', 'meta_template_name', 'meta_language', 'provider_validation', 'approval_status'])
            ->keyBy(fn (MessageTemplate $t) => $t->meta_template_name.'|'.($t->meta_language ?: ''));

        return ApiResponse::success([
            'ok' => $result['ok'],
            'detail' => $result['detail'],
            'templates' => array_map(function (array $t) use ($local) {
                $match = $local->get($t['name'].'|'.($t['language'] ?? '')) ?? $local->first(fn ($l) => $l->meta_template_name === $t['name'] && blank($t['language']));

                return $t + [
                    'message_uuid' => $match?->uuid,
                    'validation' => $match?->provider_validation,
                    'approval_status' => $match?->approval_status,
                ];
            }, $result['templates']),
        ]);
    }

    /** Messages whose outcome nobody can prove, for a person to settle from the provider's own record. */
    public function reviews(Request $request)
    {
        $this->authorize('create', Integration::class);

        $rows = WhatsappManualReview::query()
            ->where('status', WhatsappManualReview::OPEN)
            ->with('message:id,uuid,lead_id,message_type,template_name,unknown_outcome_at,failure_reason')
            ->latest('id')->limit(50)->get()
            ->map(fn (WhatsappManualReview $r) => [
                'uuid' => $r->uuid,
                'reference' => $r->log_reference,
                'reason' => $r->reason,
                'message_type' => $r->message?->message_type,
                'template_name' => $r->message?->template_name,
                'detail' => $r->message?->failure_reason,
                'since' => $r->created_at?->toIso8601String(),
            ]);

        return ApiResponse::success(['reviews' => $rows]);
    }

    public function resolveReview(Request $request, string $uuid)
    {
        $this->authorize('create', Integration::class);

        $data = $request->validate(['sent' => ['required', 'boolean']]);

        $review = WhatsappManualReview::query()->where('uuid', $uuid)->where('status', WhatsappManualReview::OPEN)->firstOrFail();

        UnknownOutcome::resolve($review, (bool) $data['sent'], $request->user()->id);

        $this->audit->log('integration.whatsapp_review_resolved', $request->user(), $this->manager->integration(), ['sent' => (bool) $data['sent'], 'reference' => $review->log_reference]);

        return ApiResponse::success(['resolved' => true]);
    }

    public function rotateVerifyToken(Request $request)
    {
        $this->authorize('create', Integration::class);

        $integration = $this->manager->integration();

        if (! $integration) {
            return ApiResponse::error('WhatsApp is not configured yet.', null, 422);
        }

        $token = Str::random(32);
        $integration->forceFill([
            'credentials' => array_merge($integration->credentials ?? [], ['verify_token' => $token]),
        ])->save();

        $this->audit->log('integration.whatsapp_verify_token_rotated', $request->user(), $integration);

        // Shown once, on the way out of the rotation — the same contract as the
        // inbound webhook secrets.
        return ApiResponse::success([
            'verify_token' => $token,
            'notice' => 'Copy this token into the Meta app now — it cannot be shown again.',
        ]);
    }

    public function disconnect(Request $request)
    {
        $this->authorize('create', Integration::class);

        $integration = $this->manager->integration();

        if (! $integration) {
            return ApiResponse::noContent();
        }

        // Credentials are destroyed, not just deactivated. "Disconnect" has to
        // mean the token is gone, or it is a checkbox pretending to be one.
        $integration->forceFill([
            'credentials' => [],
            'config' => [],
            'is_active' => false,
            'status' => Integration::NOT_CONNECTED,
            'last_error' => null,
        ])->save();

        $this->audit->log('integration.whatsapp_disconnected', $request->user(), $integration);

        return ApiResponse::success($this->present($integration->refresh()), 'Disconnected.');
    }

    /**
     * Meta identifies a delivery by phone number id alone, so two workspaces
     * holding the same one would route each other's conversations.
     */
    private function guardPhoneNumberIsNotClaimedElsewhere(?string $phoneNumberId, Integration $integration): void
    {
        if (! filled($phoneNumberId)) {
            return;
        }

        $taken = $this->context->withoutScope(fn () => Integration::query()
            ->where('provider', IntegrationProvider::Whatsapp)
            ->whereRaw("config->>'phone_number_id' = ?", [$phoneNumberId])
            ->where('id', '!=', $integration->id)
            ->exists());

        if ($taken) {
            throw ValidationException::withMessages([
                'phone_number_id' => ['This WhatsApp number is already connected to another workspace.'],
            ]);
        }
    }

    private function present(?Integration $integration): array
    {
        $config = $integration?->config ?? [];
        $credentials = $integration?->credentials ?? [];

        return [
            'status' => $this->manager->status($integration),
            'mode' => $this->manager->isLive($integration) ? 'live' : 'mock',
            'can_send' => $this->manager->canSend($integration),
            'is_active' => (bool) ($integration?->is_active ?? false),
            'provider' => $config['provider'] ?? 'meta',
            // Presence and the last four characters, so a token can be told
            // apart from another; the value itself never leaves the database.
            // The platform owner may pause entering or replacing a token; a saved one keeps working.
            'wsla_token_locked' => config('services.wsla.token_policy') === 'locked',
            'has_wsla_token' => filled($credentials['wsla_token'] ?? null),
            'wsla_token_last4' => filled($credentials['wsla_token'] ?? null)
                ? substr((string) $credentials['wsla_token'], -4)
                : null,
            'phone_number_id' => $config['phone_number_id'] ?? null,
            'business_account_id' => $config['business_account_id'] ?? null,
            // Presence only. The values never leave the database.
            'has_access_token' => filled($credentials['access_token'] ?? null),
            'has_app_secret' => filled($credentials['app_secret'] ?? null),
            'has_verify_token' => filled($credentials['verify_token'] ?? null),
            'webhook_url' => url('/api/v1/integrations/whatsapp/webhook'),
            'channel_state' => $this->manager->channelState($integration),
            // What became of what Meta delivered to this number, by cause: nothing is shown as zero when nothing was counted.
            'inbound' => $this->inboundTally($integration),
            'last_error' => $integration?->last_error,
            'last_synced_at' => $integration?->last_synced_at?->toIso8601String(),
        ];
    }

    /**
     * Refusals and failures counted for this workspace's own number, by cause (invalid_signature, processing_failed).
     * Tenant scope applies to the table, so another workspace's tally can never appear here.
     *
     * @return array<string, array{count:int, last_at:?string}>
     */
    private function inboundTally(?Integration $integration): array
    {
        if ($integration === null) {
            return [];
        }

        return WhatsappEvent::query()
            ->where('event_type', WhatsappEvent::TYPE_REJECTED)
            ->where('integration_id', $integration->id)
            ->selectRaw('outcome, sum(occurrences) as n, max(last_seen_at) as last_at')
            ->groupBy('outcome')->get()
            ->mapWithKeys(fn ($row) => [(string) $row->outcome => ['count' => (int) $row->n, 'last_at' => $row->last_at ? Carbon::parse($row->last_at)->toIso8601String() : null]])
            ->all();
    }
}
