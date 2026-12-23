<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Mail\Mailbox\Mailbox;
use App\Domain\Mail\Mailbox\MailboxOAuth;
use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Where Google or Microsoft sends the browser back to after a workspace admin approved a mailbox.
 *
 * Unauthenticated by necessity: it is a redirect from another origin and carries nothing of ours but the sealed state.
 * Everything it trusts comes from there, and from the one-time verifier held server-side under the state's nonce — so a
 * forged, expired, replayed or cross-provider return writes nothing. It always ends by putting the person back on the
 * integrations screen with a reason, never a stack trace and never a blank page on the API's domain.
 */
class MailboxOAuthController extends Controller
{
    public function __construct(
        private readonly MailboxOAuth $oauth,
        private readonly TenantContext $tenants,
        private readonly AuditLogger $audit,
    ) {}

    public function callback(Request $request, string $provider)
    {
        abort_unless(Mailbox::supports($provider), 404);

        $payload = $this->readState($request->string('state')->toString(), $provider);

        if ($payload === null) {
            return $this->back($provider, 'invalid_state');
        }

        $personal = ($payload['scope'] ?? 'workspace') === 'personal';

        // The verifier is spent by the first return that reaches here, good or bad: a state cannot be tried twice.
        $verifier = Cache::pull('mailbox-oauth:'.$payload['nonce']);

        if (! is_string($verifier) || $verifier === '') {
            return $this->back($provider, 'invalid_state');
        }

        if (filled($error = $request->string('error')->toString())) {
            return $this->back($provider, $error === 'access_denied' ? 'declined' : 'refused', $personal);
        }

        if (blank($code = $request->string('code')->toString())) {
            return $this->back($provider, 'no_code', $personal);
        }

        $tenant = Tenant::find($payload['tenant']);
        $user = User::find($payload['user']);

        // Whoever started it must still belong to that workspace: a person removed in the meantime cannot finish. The
        // workspace's shared mailbox is an admin's to connect; a personal one is its own person's.
        if (! $tenant || ! $user || (int) $user->tenant_id !== (int) $tenant->id || ! $user->is_active
            || ($personal ? $user->isExternal() : ! $user->isAdmin())) {
            return $this->back($provider, 'invalid_state', $personal);
        }

        try {
            $tokens = $this->oauth->exchange($provider, $code, $verifier);
            $profile = $this->oauth->profile($provider, $tokens['access_token']);
        } catch (RuntimeException $e) {
            return $this->back($provider, $e->getMessage(), $personal);
        }

        // Inside the workspace's own context, explicitly: nothing about this request carries a tenant.
        $this->tenants->withTenant($tenant, function () use ($provider, $tokens, $profile, $user, $personal) {
            $ownerId = $personal ? $user->id : null;

            // One mailbox is the workspace's shared one, and one is each person's own. Connecting a second of the
            // same kind lets go of the first (a different account), and the trail says so.
            $replaced = Integration::whereIn('provider', array_map(fn (string $p) => Mailbox::enum($p)->value, Mailbox::PROVIDERS))->get()
                ->filter(fn (Integration $i) => Mailbox::ownerId($i) === $ownerId
                    && $i->status !== Integration::NOT_CONNECTED
                    && ! (Mailbox::providerOf($i) === $provider && strtolower((string) ($i->config['address'] ?? '')) === $profile['address']));

            foreach ($replaced as $existing) {
                $this->oauth->revoke($existing);
                $this->audit->log('mailbox.replaced', $user, $existing, ['provider' => Mailbox::providerOf($existing), 'by' => $provider]);
            }

            $connection = $this->oauth->store($provider, $tokens, $profile, $ownerId);

            $this->audit->log('mailbox.connected', $user, $connection, ['provider' => $provider, 'scope' => $tokens['scope'], 'personal' => $personal]);
        });

        return $this->back($provider, null, $personal);
    }

    /** @return array{tenant:int,user:int,provider:string,nonce:string}|null */
    private function readState(string $state, string $provider): ?array
    {
        if ($state === '') {
            return null;
        }

        try {
            $payload = decrypt($state);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($payload) || blank($payload['tenant'] ?? null) || blank($payload['nonce'] ?? null) || ($payload['provider'] ?? null) !== $provider) {
            return null;
        }

        if ((int) ($payload['issued'] ?? 0) + MailboxController::STATE_TTL_SECONDS < now()->timestamp) {
            return null;
        }

        return $payload;
    }

    private function back(string $provider, ?string $reason, bool $personal = false)
    {
        $app = rtrim((string) config('integrations.app_url'), '/');

        // A person's own mailbox is connected from the conversation, and they may not have the integrations screen.
        return redirect()->away($app.($personal ? '/inbox' : '/integrations').'?mailbox='.$provider.'&result='.($reason === null ? 'connected' : 'error')
            .($reason === null ? '' : '&reason='.urlencode($reason)).($personal ? '' : '#settings-email'));
    }
}
