<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integrations\MetaOAuth;
use App\Enums\IntegrationProvider;
use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\MetaDeletionRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A workspace's Meta account: connecting it, letting go of it, and the two
 * callbacks Meta makes on its own when a person removes the app or asks for
 * their data to be deleted.
 *
 * Same shape as the Google connection and for the same reasons: starting is an
 * ordinary authenticated call; coming back is a redirect from another origin
 * that carries nothing of ours but the state we signed.
 */
class MetaOAuthController extends Controller
{
    private const STATE_TTL_SECONDS = 900;

    public function __construct(
        private readonly MetaOAuth $oauth,
        private readonly TenantContext $tenants,
        private readonly AuditLogger $audit,
    ) {}

    public function start(Request $request)
    {
        $this->authorize('create', Integration::class);

        if (! $this->oauth->configured()) {
            return ApiResponse::error('Meta is not configured on this platform.', null, 503);
        }

        $state = Crypt::encryptString(json_encode([
            // Tells a Meta state from a Google one: both are signed with the same key.
            'p' => 'meta',
            'tenant' => $request->user()->tenant_id,
            'user' => $request->user()->id,
            'issued' => now()->timestamp,
            'nonce' => Str::random(16),
        ]));

        return ApiResponse::success(['url' => $this->oauth->authorizeUrl($state)]);
    }

    /** Meta sends the browser here. Unauthenticated by necessity; everything it trusts is in the signed state. */
    public function callback(Request $request)
    {
        $payload = $this->readState($request->string('state')->toString());

        if ($payload === null) {
            return $this->back('invalid_state');
        }

        if (filled($request->string('error')->toString())) {
            return $this->back($request->string('error_reason')->toString() === 'user_denied' ? 'declined' : 'refused');
        }

        if (blank($code = $request->string('code')->toString())) {
            return $this->back('no_code');
        }

        $tenant = Tenant::find($payload['tenant']);

        if (! $tenant) {
            return $this->back('invalid_state');
        }

        try {
            $grant = $this->oauth->exchange($code);
        } catch (RuntimeException $e) {
            return $this->back($e->getMessage());
        }

        $this->tenants->withTenant($tenant, function () use ($grant, $payload) {
            $connection = $this->oauth->store($grant);

            $this->audit->log('meta.connected', User::find($payload['user']), $connection, [
                'permissions' => $grant['granted'],
            ]);
        });

        return $this->back(null);
    }

    public function disconnect(Request $request)
    {
        $this->authorize('create', Integration::class);

        $connection = Integration::where('provider', IntegrationProvider::Meta->value)->first();

        if (! $connection) {
            return ApiResponse::success(null, 'Already disconnected.');
        }

        $this->oauth->revoke($connection);
        $this->audit->log('meta.disconnected', $request->user(), $connection);

        return ApiResponse::success(null, 'Disconnected.');
    }

    /**
     * Meta tells us a person removed the app from their account.
     *
     * Public, so the body is believed only after its signature checks out. A
     * request that fails that answers 400 and touches nothing. One that
     * verifies answers 200 whether or not we held anything for that person.
     */
    public function deauthorize(Request $request)
    {
        $parsed = $this->oauth->parseSignedRequest($request->string('signed_request')->toString());

        if ($parsed === null) {
            return response()->json(['success' => false, 'message' => 'invalid_signed_request'], 400);
        }

        $this->clearConnectionsOf($parsed['user_id'], 'meta.deauthorized');

        return response()->json(['success' => true]);
    }

    /**
     * Meta forwards a person's request to have their data deleted.
     *
     * Meta requires exactly this answer: a status page and a confirmation code.
     * What we hold that came from Meta about the person is the token and who
     * they are; both go. Leads captured through a workspace's forms belong to
     * that workspace's advertiser — the status page says so.
     */
    public function dataDeletion(Request $request)
    {
        $parsed = $this->oauth->parseSignedRequest($request->string('signed_request')->toString());

        if ($parsed === null) {
            return response()->json(['success' => false, 'message' => 'invalid_signed_request'], 400);
        }

        $cleared = $this->clearConnectionsOf($parsed['user_id'], 'meta.data_deleted');

        $record = MetaDeletionRequest::create([
            'code' => Str::lower(Str::random(32)),
            'subject_hash' => hash('sha256', $parsed['user_id']),
            'connections_cleared' => $cleared,
            'completed_at' => now(),
        ]);

        return response()->json([
            'url' => route('meta.deletion.status', ['code' => $record->code]),
            'confirmation_code' => $record->code,
        ]);
    }

    /** The page Meta shows the person. Public, and says nothing that identifies anyone. */
    public function deletionStatus(string $code)
    {
        $record = MetaDeletionRequest::where('code', $code)->first();

        if (! $record) {
            abort(404);
        }

        $when = e($record->completed_at?->toDateString() ?? '');
        $ref = e($record->code);

        return response(<<<HTML
<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>حالة طلب حذف البيانات</title></head>
<body style="font-family:system-ui,sans-serif;max-width:34rem;margin:3rem auto;padding:0 1rem;line-height:1.8">
<h1 style="font-size:1.3rem">اكتمل حذف بياناتك</h1>
<p>حذفنا ما نحتفظ به عنك من ميتا: رمز الوصول ومعرّفك. تاريخ الإكمال: {$when}.</p>
<p>العملاء المحتملون الذين سجّلوا عبر نماذج إعلانات شركة ما تعود بياناتهم لتلك الشركة، وللطلب بشأنها راجع صفحة حذف البيانات.</p>
<p>رقم المرجع: <code>{$ref}</code></p>
<hr>
<p dir="ltr" lang="en" style="text-align:left">Your data deletion is complete. We deleted the access token and identifier we held from Meta. Reference: <code>{$ref}</code>.</p>
</body></html>
HTML, 200, ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
    }

    /** Clears every workspace's Meta connection that belongs to this Meta person. Returns how many. */
    private function clearConnectionsOf(string $metaUserId, string $action): int
    {
        $connections = Integration::withoutGlobalScopes()
            ->where('provider', IntegrationProvider::Meta->value)
            ->whereRaw("config->>'meta_user_id' = ?", [$metaUserId])
            ->get();

        foreach ($connections as $connection) {
            $tenant = Tenant::find($connection->tenant_id);

            if (! $tenant) {
                continue;
            }

            $this->tenants->withTenant($tenant, function () use ($connection, $action, $tenant) {
                $this->oauth->forget($connection);
                $this->audit->logForTenant($tenant->id, $action, null, $connection);
            });
        }

        return $connections->count();
    }

    /** @return array{tenant:int,user:int}|null */
    private function readState(string $state): ?array
    {
        if ($state === '') {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($state), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($payload) || ($payload['p'] ?? null) !== 'meta' || blank($payload['tenant'] ?? null)) {
            return null;
        }

        if ((int) ($payload['issued'] ?? 0) + self::STATE_TTL_SECONDS < now()->timestamp) {
            return null;
        }

        return $payload;
    }

    private function back(?string $reason)
    {
        $app = rtrim((string) config('integrations.app_url'), '/');

        return redirect()->away($app.'/integrations?meta='.($reason === null ? 'connected' : 'error')
            .($reason === null ? '' : '&reason='.urlencode($reason)));
    }
}
