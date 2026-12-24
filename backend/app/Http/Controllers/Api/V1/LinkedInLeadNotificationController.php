<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Integrations\RejectedDeliveries;
use App\Enums\IntegrationProvider;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessLinkedInLead;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * LinkedIn Lead Sync notifications (`/rest/leadNotifications`), as the Lead Sync documentation describes them.
 *
 * One callback for the whole app, like Meta's: LinkedIn first asks the address a question (GET with a
 * `challengeCode`, answered with its HMAC-SHA256 under the app's client secret), and then signs every delivery
 * (`X-LI-Signature` = HMAC-SHA256 of "hmacsha256=" + the raw body). The notification carries a response id and an
 * owner, no answers: the job reads the response with the owner workspace's approved token.
 *
 * Status: AWAITING_CREDENTIALS. Needs the platform's LinkedIn app, the Lead Sync program and the console switch
 * `linkedin.lead_sync`; never tried against LinkedIn.
 */
class LinkedInLeadNotificationController extends Controller
{
    private const API = 'https://api.linkedin.com/rest';

    private const MAX_NOTIFICATIONS = 100;

    public function __construct(private AuditLogger $audit, private RejectedDeliveries $rejected) {}

    /** LinkedIn's address check: proves this endpoint holds the app's client secret. */
    public function verify(Request $request)
    {
        $secret = (string) config('integrations.linkedin.client_secret');
        $code = (string) $request->query('challengeCode', '');

        if ($secret === '' || $code === '' || strlen($code) > 100) {
            return response('Verification failed.', 403);
        }

        return response()->json(['challengeCode' => $code, 'challengeResponse' => hash_hmac('sha256', $code, $secret)]);
    }

    public function receive(Request $request)
    {
        $raw = $request->getContent();

        if (strlen($raw) > (int) config('integrations.webhooks.max_body_bytes')) {
            return response('Payload too large.', 413);
        }

        $secret = (string) config('integrations.linkedin.client_secret');
        $given = strtolower((string) $request->header('X-LI-Signature', ''));

        // Checked against the raw bytes before anything in the body is believed.
        if ($secret === '' || $given === '' || ! hash_equals(hash_hmac('sha256', 'hmacsha256='.$raw, $secret), $given)) {
            if (($integration = $this->rejected->forLinkedInBody($raw)) !== null) {
                $this->rejected->note($integration);
            }

            return response('Invalid signature.', 403);
        }

        $body = json_decode($raw, true);
        $items = is_array($body) ? (array_is_list($body) ? $body : [$body]) : [];

        foreach (array_slice($items, 0, self::MAX_NOTIFICATIONS) as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'LEAD_ACTION' || ($item['leadAction'] ?? null) !== 'CREATED') {
                continue;
            }

            $response = preg_match('/^urn:li:leadGenFormResponse:([A-Za-z0-9_\-]{1,100})$/', (string) ($item['leadGenFormResponse'] ?? ''), $r) === 1 ? $r[1] : null;
            $account = preg_match('/^urn:li:sponsoredAccount:(\d{1,20})$/', (string) data_get($item, 'owner.sponsoredAccount', ''), $a) === 1 ? $a[1] : null;

            // Without both, no workspace can be named: signed, but not ours to act on.
            if ($response !== null && $account !== null) {
                ProcessLinkedInLead::dispatch($account, $response);
            }
        }

        // Anything signed is answered 2xx so LinkedIn does not retry what we deliberately ignore.
        return response('OK', 200);
    }

    /**
     * Ask LinkedIn to notify this workspace's sponsored account's leads at the app's callback.
     * Goes through the workspace's own approved connection and the account chosen for leads.
     */
    public function subscribe(Request $request)
    {
        $this->authorize('create', Integration::class);
        abort_unless((bool) config('integrations.linkedin.lead_sync'), 422, 'Lead Sync is not switched on for this platform.');
        abort_unless(filled(config('integrations.linkedin.client_secret')), 422, 'The platform\'s LinkedIn app is not set up.');

        $connection = AdConnection::for('linkedin');
        abort_unless($connection?->exists && $connection->setting('via') === 'oauth' && $connection->is_active, 422, 'Connect LinkedIn by approving it first.');

        $integration = Integration::query()->where('provider', IntegrationProvider::LinkedIn->value)->first();
        $account = (string) ($integration?->credentials['account_id'] ?? '');
        abort_unless($integration !== null && preg_match('/^\d{1,20}$/', $account) === 1, 422, 'Choose the account to take leads from first.');

        try {
            $reply = Http::withToken((string) app(AdOAuth::class)->accessToken($connection))->acceptJson()->timeout(30)
                ->withHeaders(['LinkedIn-Version' => (string) config('integrations.linkedin.api_version'), 'X-Restli-Protocol-Version' => '2.0.0'])
                ->post(self::API.'/leadNotifications', [
                    'webhook' => rtrim((string) config('integrations.app_url'), '/').'/api/v1/integrations/linkedin/webhook',
                    'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:'.$account],
                    'leadType' => 'SPONSORED',
                ]);
        } catch (Throwable) {
            return ApiResponse::error('unreachable', null, 502);
        }

        if ($reply->failed()) {
            // Never the reply's body.
            return ApiResponse::error('refused', ['status' => $reply->status()], 422);
        }

        $integration->forceFill(['config' => array_merge((array) $integration->config, ['notifications_at' => now()->toIso8601String()])])->saveQuietly();
        $this->audit->log('integration.linkedin_lead_notifications', $request->user(), $integration, ['account' => $account]);

        return ApiResponse::success(['ok' => true, 'subscribed_at' => $integration->config['notifications_at']]);
    }

    /** Whether this workspace asked for notifications, and when. */
    public function status()
    {
        $this->authorize('viewAny', Integration::class);
        $integration = Integration::query()->where('provider', IntegrationProvider::LinkedIn->value)->first();

        return ApiResponse::success([
            'available' => (bool) config('integrations.linkedin.lead_sync') && filled(config('integrations.linkedin.client_secret')),
            'subscribed_at' => $integration?->config['notifications_at'] ?? null,
        ]);
    }
}
