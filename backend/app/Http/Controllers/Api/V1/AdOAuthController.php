<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Campaigns\AdOAuth;
use App\Http\Controllers\Controller;
use App\Jobs\MigrateManualConnection;
use App\Jobs\SyncAdConnection;
use App\Models\Integration;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Sending an admin to an ad platform to approve, and receiving them back. */
class AdOAuthController extends Controller
{
    private const STATE_TTL_SECONDS = 900;

    public function __construct(private AdOAuth $oauth, private TenantContext $tenants, private AuditLogger $audit) {}

    public function start(Request $request, string $platform)
    {
        $this->authorize('create', Integration::class);
        abort_unless(AdOAuth::supports($platform), 404);

        if (! $this->oauth->available($platform)) {
            return ApiResponse::error('This platform’s app is not set up on the server yet.', null, 503);
        }

        $state = Crypt::encryptString(json_encode([
            'p' => 'ads:'.$platform,
            'tenant' => $request->user()->tenant_id,
            'user' => $request->user()->id,
            'issued' => now()->timestamp,
            'nonce' => Str::random(24),
        ]));

        return ApiResponse::success(['url' => $this->oauth->authorizeUrl($platform, $state)]);
    }

    /** Public by necessity: the platform sends the browser here. Only the sealed state is believed, and only once. */
    public function callback(Request $request, string $platform)
    {
        abort_unless(AdOAuth::supports($platform), 404);
        $state = $this->readState($request->string('state')->toString(), $platform);

        if ($state === null) {
            return $this->back($platform, 'invalid_state');
        }

        // TikTok calls the code `auth_code`.
        $code = $request->string('auth_code')->toString() ?: $request->string('code')->toString();

        if (filled($request->string('error')->toString()) || $code === '') {
            return $this->back($platform, 'declined');
        }

        $tenant = Tenant::query()->whereKey($state['tenant'])->where('is_active', true)->first();
        $user = $tenant ? User::withoutGlobalScopes()->whereKey($state['user'])->where('tenant_id', $tenant->id)->where('is_active', true)->first() : null;

        if (! $user) {
            return $this->back($platform, 'invalid_state');
        }

        try {
            $tokens = $this->oauth->exchange($platform, $code);
        } catch (RuntimeException $e) {
            return $this->back($platform, 'exchange_failed');
        } catch (Throwable $e) {
            // The class only: the message of a failed request can carry the code or the app's secret.
            logger()->warning('Ad platform token exchange failed', ['platform' => $platform, 'error' => $e::class]);

            return $this->back($platform, 'exchange_failed');
        }

        $verifying = $this->tenants->withTenant($tenant, function () use ($platform, $tokens, $user) {
            $connection = $this->oauth->store($platform, $tokens);
            $this->audit->log('ad_connection.approved', $user, $connection, ['platform' => $platform]);

            return $connection->migration_state === 'verifying';
        });

        // The campaigns come in by themselves; nobody has to press anything after approving. A hand-typed connection
        // is first checked against what it already holds, and only then moved (and read).
        $verifying ? MigrateManualConnection::dispatch($tenant->id, $platform) : SyncAdConnection::dispatch($tenant->id, $platform);

        return $this->back($platform, null);
    }

    private function readState(string $state, string $platform): ?array
    {
        try {
            $payload = json_decode(Crypt::decryptString($state), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($payload) || ($payload['p'] ?? null) !== 'ads:'.$platform
            || (int) ($payload['issued'] ?? 0) + self::STATE_TTL_SECONDS < now()->timestamp) {
            return null;
        }

        return Cache::add('ad-oauth:'.($payload['nonce'] ?? ''), true, self::STATE_TTL_SECONDS) ? $payload : null;
    }

    private function back(string $platform, ?string $reason)
    {
        $query = http_build_query(['view' => 'ads', 'platform' => $platform, 'ads' => $reason ?? 'connected']);

        return redirect()->away(rtrim((string) config('integrations.app_url'), '/').'/integrations?'.$query);
    }
}
