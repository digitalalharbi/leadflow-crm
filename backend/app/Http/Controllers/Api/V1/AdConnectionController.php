<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Campaigns\AdPlatform;
use App\Domain\Campaigns\AdPlatformRegistry;
use App\Domain\Campaigns\CampaignSyncer;
use App\Domain\Campaigns\Contracts\AdPlatformAdapter;
use App\Domain\Campaigns\PlatformVerification;
use App\Domain\Platform\PlatformAppCatalog;
use App\Domain\Platform\ProviderKeys;
use App\Http\Controllers\Controller;
use App\Models\AdAccount;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\WebhookEndpoint;
use App\Services\AuditLogger;
use App\Services\Integrations\ApprovedCredentials;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Connecting an ad account for campaign management. Admins only: these are the
 * keys to somebody's advertising budget.
 */
class AdConnectionController extends Controller
{
    public function __construct(private AdPlatformRegistry $registry, private PlatformVerification $verification, private AuditLogger $audit) {}

    public function show(string $platform)
    {
        $this->authorize('viewAny', Integration::class);
        abort_unless(in_array($platform, AdPlatform::values(), true), 404);

        return ApiResponse::success(['connection' => $this->present($platform)]);
    }

    public function update(Request $request, string $platform)
    {
        $this->authorize('create', Integration::class);
        abort_unless(in_array($platform, AdPlatform::values(), true), 404);
        $adapter = $this->registry->get($platform);

        $keys = array_merge($adapter->requiredCredentials(), array_values(array_intersect($adapter->optionalSettings(), ['app_id', 'secret', 'refresh_token', 'client_id', 'client_secret', 'login_customer_id'])));

        $data = $request->validate([
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:4000'],
            'config' => ['nullable', 'array'],
            'config.account_ids' => ['nullable', 'array', 'max:50'],
            'config.account_ids.*' => ['string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'config.page_ids' => ['nullable', 'array', 'max:50'],
            'config.page_ids.*' => ['string', 'max:64', 'regex:/^\d+$/'],
            'config.api_version' => ['nullable', 'string', 'max:16', 'regex:/^v?\d+(\.\d+)?$/'],
            'config.funding_instrument_id' => ['nullable', 'string', 'max:64'],
            'config.login_customer_id' => ['nullable', 'string', 'max:32'],
            'mode' => ['nullable', Rule::in(['live', 'sandbox'])],
        ]);

        $connection = AdConnection::query()->firstOrNew(['platform' => $platform]);

        // The platform's app is the owner's: a workspace connects by approving, and only a connection that already holds
        // hand-typed keys may go on being written until it is moved. Nothing a workspace types can start a new one.
        if (! ProviderKeys::mayTypeKeys($platform, $connection) && filled(array_filter($data['credentials'] ?? [], 'filled'))) {
            throw ValidationException::withMessages(['credentials' => ['keys_by_approval']]);
        }
        // Sandbox is a demo of the platform, not something a workspace switches on for itself.
        if (AdOAuth::supports($platform) && ($data['mode'] ?? null) === 'sandbox' && $connection->mode !== 'sandbox') {
            throw ValidationException::withMessages(['mode' => ['keys_by_approval']]);
        }

        // Only the keys this platform uses are stored; a blank one keeps what is there.
        $credentials = $connection->credentials ?? [];
        foreach ($data['credentials'] ?? [] as $key => $value) {
            if (in_array($key, $keys, true) && filled($value)) {
                $credentials[$key] = $value;
            }
        }

        $via = filled(array_filter($data['credentials'] ?? [], 'filled')) ? null : $connection->setting('via');

        $expires = $via === null ? null : $connection->setting('expires_at');

        $connection->fill([
            'credentials' => $credentials,
            'config' => array_filter(['via' => $via, 'expires_at' => $expires] + ($data['config'] ?? $connection->config ?? []), fn ($v) => $v !== null && $v !== []),
            'mode' => $data['mode'] ?? $connection->mode ?? 'live',
            'is_active' => true,
        ]);
        // New credentials prove nothing yet.
        $connection->forceFill(['last_test_ok_at' => null, 'last_sync_ok_at' => null, 'last_error' => null])->save();

        // Which keys changed, never their values.
        $this->audit->log('ad_connection.saved', $request->user(), $connection, ['platform' => $platform, 'keys' => array_keys(array_filter($data['credentials'] ?? [], 'filled'))]);

        return ApiResponse::success(['connection' => $this->present($platform)]);
    }

    /** Ask the platform who we are: the cheapest call that proves the credentials. */
    public function test(string $platform)
    {
        $this->authorize('create', Integration::class);
        $connection = AdConnection::query()->where('platform', $platform)->firstOrFail();
        $adapter = $this->registry->get($platform);

        if (! $adapter->isConfigured($connection)) {
            return ApiResponse::error('missing_credentials', null, 422);
        }

        try {
            $accounts = $adapter->accounts($connection);
            $connection->forceFill(['last_test_ok_at' => now(), 'last_error' => null])->save();

            return ApiResponse::success(['ok' => true, 'accounts' => count($accounts), 'connection' => $this->present($platform)]);
        } catch (Throwable $e) {
            $connection->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return ApiResponse::success(['ok' => false, 'error' => $e->getMessage(), 'connection' => $this->present($platform)]);
        }
    }

    /** Every account the connection can reach, with the ones that are synced marked. */
    public function accounts(string $platform)
    {
        $this->authorize('create', Integration::class);
        [$connection, $adapter] = $this->connected($platform);

        // Asked without the current choice, or the list would only ever hold what is already chosen.
        $everything = clone $connection;
        $everything->config = array_diff_key($connection->config ?? [], ['account_ids' => true]);
        $chosen = array_map('strval', (array) $connection->setting('account_ids', []));

        try {
            $accounts = $adapter->accounts($everything);
        } catch (Throwable $e) {
            return ApiResponse::error(mb_substr($e->getMessage(), 0, 300), null, 422);
        }

        return ApiResponse::success(['accounts' => array_map(fn (array $a) => [
            'id' => (string) $a['external_id'], 'name' => $a['name'] ?? null, 'currency' => $a['currency'] ?? null,
            'selected' => $chosen === [] || in_array((string) $a['external_id'], $chosen, true),
        ], $accounts)]);
    }

    /** Which accounts are synced. An empty list means all of them. */
    public function chooseAccounts(Request $request, string $platform)
    {
        $this->authorize('create', Integration::class);
        [$connection] = $this->connected($platform);
        abort_unless($connection->exists, 422, 'Connect this platform first.');

        $data = $request->validate(['ids' => ['present', 'array', 'max:50'], 'ids.*' => ['string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/']]);
        $config = array_diff_key($connection->config ?? [], ['account_ids' => true]);
        $connection->forceFill(['config' => $data['ids'] === [] ? $config : $config + ['account_ids' => array_values($data['ids'])]])->save();
        $this->audit->log('ad_connection.accounts_chosen', $request->user(), $connection, ['platform' => $platform, 'count' => count($data['ids'])]);

        return ApiResponse::success(['connection' => $this->present($platform)]);
    }

    /** Read this platform now rather than at the next round. */
    public function sync(CampaignSyncer $syncer, string $platform)
    {
        $this->authorize('create', Integration::class);
        [$connection] = $this->connected($platform);
        $result = $syncer->sync($connection, 7);

        if ($result['error'] !== null) {
            return ApiResponse::error(mb_substr($result['error'], 0, 300), null, 422);
        }

        return ApiResponse::success($result);
    }

    /** Bring this account's lead forms in too, on the same approval: no second token to paste. */
    public function leadsFrom(Request $request, string $platform)
    {
        $this->authorize('create', Integration::class);
        $accountKey = ApprovedCredentials::ACCOUNT_KEY[$platform] ?? ($platform === 'x' ? 'account_id' : null);
        abort_unless($accountKey !== null, 404);
        [$connection] = $this->connected($platform);
        // X has no approval to redo: it is connected with the workspace's own keys.
        abort_unless($connection->exists && ($connection->setting('via') === 'oauth' || $platform === 'x'), 422, 'Connect this platform by approving it first.');

        $data = $request->validate([
            'account_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            // TikTok hands leads out per instant-form page.
            'page_id' => [$platform === 'tiktok' ? 'required' : 'nullable', 'string', 'max:64', 'regex:/^\d+$/'],
        ]);

        $integration = Integration::query()->firstOrNew(['provider' => $platform]);
        $integration->fill([
            'name' => $integration->name ?: ucfirst($platform),
            'status' => Integration::CONNECTED,
            'is_active' => true,
            'last_error' => null,
            'credentials' => [$accountKey => $data['account_id']],
            'config' => array_filter(['via' => 'ads', 'page_id' => $data['page_id'] ?? null] + ($integration->config ?? [])),
        ]);
        $integration->forceFill(['consecutive_failures' => 0, 'next_attempt_at' => null])->save();
        $this->audit->log('integration.from_approval', $request->user(), $integration, ['platform' => $platform]);

        // Snapchat sends its leads to us by webhook: the workspace's own address is made here, forms are added after.
        $webhook = null;
        if ($platform === 'snapchat') {
            $endpoint = WebhookEndpoint::query()->where('integration_id', $integration->id)->where('is_active', true)->first() ?? WebhookEndpoint::issue($integration->id, 'Snapchat lead forms')[0];
            $webhook = rtrim((string) config('integrations.app_url'), '/').'/api/v1/integrations/snapchat/webhook/'.$endpoint->key;
        }

        return ApiResponse::success(['ok' => true, 'webhook_url' => $webhook]);
    }

    /** @return array{AdConnection, AdPlatformAdapter} */
    private function connected(string $platform): array
    {
        abort_unless(in_array($platform, AdPlatform::values(), true), 404);
        $connection = AdConnection::for($platform);
        $adapter = $this->registry->get($platform);
        abort_unless($connection !== null && $adapter->isImplemented() && $adapter->isConfigured($connection), 422, 'Connect this platform first.');

        return [$connection, $adapter];
    }

    public function destroy(Request $request, string $platform)
    {
        $this->authorize('create', Integration::class);
        $connection = AdConnection::query()->where('platform', $platform)->first();
        // Handed back to the platform first where it documents a way, while the token is still ours to present.
        $revoke = $connection !== null && $connection->is_active ? app(AdOAuth::class)->revoke($connection) : AdOAuth::REVOKE_NOT_OURS;

        if ($connection !== null) {
            // The end dates and the "reconnect" flag belong to the grant that is gone: left behind they would warn about it forever.
            $connection->forceFill([
                'is_active' => false, 'credentials' => null, 'last_error' => null,
                'config' => array_diff_key((array) $connection->config, array_flip(['expires_at', 'access_expires_at', 'needs_reconnect', 'reconnect_reason'])),
            ])->save();
        }

        $this->audit->log('ad_connection.removed', $request->user(), null, ['platform' => $platform, 'revoke' => $revoke]);

        return ApiResponse::success(['connection' => $this->present($platform), 'revoke' => $revoke]);
    }

    public function leadForms(string $platform)
    {
        $this->authorize('viewAny', Integration::class);
        $connection = AdConnection::for($platform);
        $adapter = $this->registry->get($platform);

        if (! $adapter->isConfigured($connection)) {
            return ApiResponse::success(['supported' => $adapter->isImplemented(), 'forms' => []]);
        }

        $forms = [];
        $supported = true;

        foreach (AdAccount::query()->where('platform', $platform)->get() as $account) {
            try {
                $list = $adapter->leadForms($connection, $account);
            } catch (Throwable $e) {
                return ApiResponse::success(['supported' => true, 'forms' => $forms, 'error' => $e->getMessage()]);
            }

            if ($list === null) {
                $supported = false;
                break;
            }

            foreach ($list as $form) {
                $forms[] = $form + ['account' => $account->name ?? $account->external_id];
            }
        }

        return ApiResponse::success(['supported' => $supported, 'forms' => $forms]);
    }

    /**
     * Whether an approval needs doing again, and why: the grant has ended (Meta and LinkedIn tokens last about sixty
     * days) or the platform refused the token on the last read. A connection typed in by hand has no approval to redo.
     *
     * @return array{needed: bool, reason: ?string, expires_at: ?string, renewed_at: ?string}
     */
    private function reconnect(?AdConnection $connection): array
    {
        if ($connection === null || ! $connection->exists || $connection->setting('via') !== 'oauth') {
            return ['needed' => false, 'reason' => null, 'expires_at' => null, 'renewed_at' => null];
        }

        $expires = $connection->setting('expires_at');
        $ended = $expires !== null && now()->greaterThan($expires);
        $refused = filled($connection->last_error) && preg_match('/\b(401|403)\b|token|unauthori[sz]ed|expired|invalid_grant/i', (string) $connection->last_error) === 1;

        // Set by the scheduled renewal when the platform refused the refresh token itself.
        $flagged = $connection->setting('needs_reconnect') === true;

        $replaced = $flagged && $connection->setting('reconnect_reason') === 'app_changed';

        return ['needed' => $ended || $refused || $flagged, 'reason' => $ended ? 'expired' : ($replaced ? 'app_changed' : ($refused || $flagged ? 'refused' : null)), 'expires_at' => $expires, 'renewed_at' => $connection->setting('renewed_at')];
    }

    private function present(string $platform): array
    {
        $adapter = $this->registry->get($platform);
        $connection = AdConnection::for($platform);
        $stored = $connection?->exists ? $connection : null;

        return [
            'platform' => $platform,
            'built' => $adapter->isImplemented(),
            'state' => $this->verification->state($adapter, $connection),
            'mode' => $connection?->mode ?? 'live',
            'required' => $adapter->requiredCredentials(),
            'optional' => $adapter->optionalSettings(),
            // Which keys are filled, never what they are.
            'filled' => array_keys(array_filter($connection?->credentials ?? [], 'filled')),
            'config' => $stored?->config ?? [],
            'capabilities' => $adapter->capabilities(),
            'last_test_ok_at' => $connection?->last_test_ok_at?->toIso8601String(),
            'last_sync_ok_at' => $connection?->last_sync_ok_at?->toIso8601String(),
            'last_error' => $connection?->last_error,
            'stand_in' => $connection !== null && ! $connection->exists,
            'reconnect' => $this->reconnect($connection),
            'oauth' => ['supported' => AdOAuth::supports($platform), 'available' => app(AdOAuth::class)->available($platform)],
            // Where the platform's app stands (the console's word), and whether this connection still holds hand-typed keys.
            'app_state' => PlatformAppCatalog::liveState($platform),
            'legacy_manual' => ProviderKeys::isLegacyManual($stored),
            'migration' => $stored?->migration_state ? ['state' => $stored->migration_state, 'note' => $stored->migration_note, 'at' => $stored->migration_at?->toIso8601String()] : null,
        ];
    }
}
