<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Mail\Mailbox\GmailMailer;
use App\Domain\Mail\Mailbox\Mailbox;
use App\Domain\Mail\Mailbox\MailboxInbox;
use App\Domain\Mail\Mailbox\MailboxOAuth;
use App\Domain\Mail\Mailbox\OutlookMailer;
use App\Domain\Mail\OutboundEmail;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Http\Controllers\Controller;
use App\Models\CommissioningRun;
use App\Models\Integration;
use App\Models\LeadMessage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Email\EmailManager;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A workspace connecting its own Gmail or Outlook account: starting the grant, what state it is in, a test, a sync
 * now, and letting go. Admin-only like every other connection; the way back from the provider is
 * `MailboxOAuthController::callback`.
 */
class MailboxController extends Controller
{
    /** How long a half-finished consent may take: long enough to choose between three accounts. */
    public const STATE_TTL_SECONDS = 900;

    public function __construct(
        private readonly MailboxOAuth $oauth,
        private readonly EmailManager $email,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Request $request)
    {
        $this->authorize('viewAny', Integration::class);

        return ApiResponse::success($this->present($request));
    }

    public function authorizeUrl(Request $request, string $provider)
    {
        $this->authorize('create', Integration::class);

        return $this->startConsent($request, $provider, 'workspace');
    }

    /**
     * A person connecting their own mailbox. Open to anyone who works leads: the connection is theirs, sends only
     * what they choose to send through it, and is never used by automation or by anyone else.
     */
    public function authorizePersonal(Request $request, string $provider)
    {
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        return $this->startConsent($request, $provider, 'personal');
    }

    private function startConsent(Request $request, string $provider, string $scope)
    {
        abort_unless(Mailbox::supports($provider), 404);

        if (! $this->oauth->configured($provider)) {
            // Ours to fix, and told apart from a workspace's own problem everywhere this connection is described.
            return ApiResponse::error('This mailbox provider is not configured on this platform.', ['provider' => ['mailbox.platform_not_configured']], 503);
        }

        [$verifier, $challenge] = MailboxOAuth::pkce();
        $nonce = Str::random(32);

        // The verifier waits server-side under the nonce; the callback takes it once. A replayed or forged return finds nothing.
        Cache::put('mailbox-oauth:'.$nonce, $verifier, self::STATE_TTL_SECONDS);

        $state = encrypt([
            'tenant' => $request->user()->tenant_id,
            'user' => $request->user()->id,
            'provider' => $provider,
            'scope' => $scope,
            'issued' => now()->timestamp,
            'nonce' => $nonce,
        ]);

        return ApiResponse::success(['url' => $this->oauth->authorizeUrl($provider, $state, $challenge)]);
    }

    public function disconnect(Request $request, string $provider)
    {
        $this->authorize('create', Integration::class);
        abort_unless(Mailbox::supports($provider), 404);

        return $this->letGo($request, Mailbox::sharedRow($provider), $provider);
    }

    /** One connection by its id: the workspace's admin may let go of any; a person only of their own. */
    public function disconnectConnection(Request $request, string $uuid)
    {
        $connection = $this->owned($request, $uuid);

        return $this->letGo($request, $connection, Mailbox::providerOf($connection));
    }

    public function testConnection(Request $request, string $uuid)
    {
        $connection = $this->owned($request, $uuid);

        return $this->testSend($request, $connection, Mailbox::providerOf($connection));
    }

    public function syncConnection(Request $request, string $uuid)
    {
        return $this->readNow($this->owned($request, $uuid));
    }

    /** A mailbox of this workspace the person may act on; anything else is not found. */
    private function owned(Request $request, string $uuid): Integration
    {
        $connection = Integration::where('uuid', $uuid)
            ->whereIn('provider', [Mailbox::enum(Mailbox::GMAIL)->value, Mailbox::enum(Mailbox::OUTLOOK)->value])
            ->firstOrFail();

        $user = $request->user();
        abort_unless($user->isAdmin() || (! $user->isExternal() && Mailbox::ownerId($connection) === (int) $user->id), 404);

        return $connection;
    }

    private function letGo(Request $request, ?Integration $connection, string $provider)
    {
        if ($connection) {
            $this->oauth->revoke($connection);
            $this->audit->log('mailbox.disconnected', $request->user(), $connection, ['provider' => $provider, 'personal' => Mailbox::isPersonal($connection)]);
        }

        return ApiResponse::success($this->present($request), 'Disconnected.');
    }

    /** What a person sees of the mailboxes they may send from: the workspace's and their own. */
    public function mine(Request $request)
    {
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        $user = $request->user();
        $usable = $this->email->mailboxes()->filter(fn (Integration $i) => ! Mailbox::isPersonal($i) || Mailbox::ownerId($i) === (int) $user->id);
        $default = $this->email->mailboxFor($user);

        return ApiResponse::success([
            'mailboxes' => $usable->map(fn (Integration $i) => [
                'id' => $i->uuid,
                'provider' => Mailbox::providerOf($i),
                'address' => (string) $i->config['address'],
                'kind' => Mailbox::isPersonal($i) ? 'personal' : 'workspace',
                'default' => $default?->id === $i->id,
            ])->values(),
            // What a person can still connect for themselves: a provider the platform has set up, while they have none of their own.
            'can_connect' => $usable->contains(fn (Integration $i) => Mailbox::ownerId($i) === (int) $user->id)
                ? []
                : array_values(array_filter(Mailbox::PROVIDERS, fn (string $p) => $this->oauth->configured($p))),
            'mine' => Integration::whereIn('provider', [Mailbox::enum(Mailbox::GMAIL)->value, Mailbox::enum(Mailbox::OUTLOOK)->value])->get()
                ->filter(fn (Integration $i) => Mailbox::ownerId($i) === (int) $user->id && $i->status !== Integration::NOT_CONNECTED)
                ->map(fn (Integration $i) => $this->row($i))->values(),
        ]);
    }

    /**
     * A real email to the person pressing the button, through the connected account and nobody else.
     *
     * The only proof a mailbox can send is that the provider accepted a message. The answer is recorded: it is what
     * lifts the connection from "entered" to "ready" in the integration ladder.
     */
    public function test(Request $request, string $provider)
    {
        $this->authorize('create', Integration::class);
        abort_unless(Mailbox::supports($provider), 404);

        return $this->testSend($request, Mailbox::sharedRow($provider), $provider);
    }

    private function testSend(Request $request, ?Integration $connection, string $provider)
    {
        if (! $connection || $connection->status !== Integration::CONNECTED) {
            return ApiResponse::error('Connect the mailbox first.', ['provider' => ['mailbox.not_connected']], 422);
        }

        $mailer = $provider === Mailbox::OUTLOOK ? new OutlookMailer($connection) : new GmailMailer($connection);
        $text = 'هذه رسالة اختبار من «مهتم». إن وصلتك فالبريد المربوط يرسل بشكل صحيح.';
        $result = $mailer->send(new OutboundEmail(
            $request->user()->email, $request->user()->name, 'اختبار البريد المربوط', '<p>'.e($text).'</p>', $text,
            (string) $connection->config['address'], (string) ($connection->config['name'] ?? ''), '', ['kind' => 'mailbox_test'],
        ));
        $reason = $result->error !== null ? mb_substr($result->error, 0, 240) : null;

        $connection->refresh();

        if ($connection->status === Integration::CONNECTED) {
            // A refused send is not a withdrawn grant: the reason is shown, the connection stays as it is.
            $connection->forceFill(['last_error' => $result->ok ? null : $reason])->save();
        }

        CommissioningRun::create([
            'ran_by' => $request->user()->id,
            'key' => 'mailbox',
            'ok' => $result->ok,
            'steps' => [['name' => $provider.'_send', 'ok' => $result->ok, 'detail' => $reason]],
        ]);

        return $result->ok
            ? ApiResponse::success(['sent_to' => $request->user()->email], 'Test email accepted by the provider.')
            : ApiResponse::error('The provider refused the test: '.$reason, null, 422);
    }

    /** Reads the mailbox for replies now, instead of at the next five-minute round. */
    public function sync(Request $request, string $provider)
    {
        $this->authorize('create', Integration::class);
        abort_unless(Mailbox::supports($provider), 404);

        return $this->readNow(Mailbox::sharedRow($provider));
    }

    private function readNow(?Integration $connection)
    {
        if (! $connection || $connection->status !== Integration::CONNECTED) {
            return ApiResponse::error('Connect the mailbox first.', ['provider' => ['mailbox.not_connected']], 422);
        }

        $result = app(MailboxInbox::class)->sync($connection);

        return $result['failed'] === null
            ? ApiResponse::success($result)
            : ApiResponse::error('The mailbox could not be read.', ['provider' => ['mailbox.'.$result['failed']]], 422);
    }

    /** @return array<string,mixed> */
    private function present(Request $request): array
    {
        $active = $this->email->mailbox();
        $rows = [];

        foreach (Mailbox::PROVIDERS as $provider) {
            $connection = Mailbox::sharedRow($provider);
            $connected = $connection !== null && filled($connection->credentials['refresh_token'] ?? null);
            $own = $connected ? $this->messagesOf($connection) : null;

            $rows[] = [
                'key' => $provider,
                'platform_configured' => $this->oauth->configured($provider),
                'connected' => $connected && $connection->status === Integration::CONNECTED,
                'address' => $connected ? ($connection->config['address'] ?? null) : null,
                'status' => $connection?->status ?? Integration::NOT_CONNECTED,
                'needs_reconnect' => Mailbox::needsReconnect($connection),
                'last_error' => $connection?->last_error,
                'last_synced_at' => $connected ? $connection->last_synced_at?->toIso8601String() : null,
                // What actually came in through it, so "working" is something a person can see.
                'replies' => $own ? (clone $own)->where('direction', MessageDirection::Inbound->value)->count() : 0,
                'sends' => $own ? (clone $own)->where('direction', MessageDirection::Outbound->value)->count() : 0,
            ];
        }

        // Every mailbox of the workspace, the people's own included: an admin sees the health of all of them.
        $all = Integration::whereIn('provider', [Mailbox::enum(Mailbox::GMAIL)->value, Mailbox::enum(Mailbox::OUTLOOK)->value])
            ->orderBy('id')->get()
            ->filter(fn (Integration $i) => $i->status !== Integration::NOT_CONNECTED && filled($i->config['address'] ?? null));
        $owners = User::whereIn('id', $all->map(fn (Integration $i) => Mailbox::ownerId($i))->filter()->unique())->get()->keyBy('id');

        return [
            'providers' => $rows,
            'active' => $active ? Mailbox::providerOf($active) : null,
            'mailboxes' => $all->map(fn (Integration $i) => $this->row($i, $owners->get(Mailbox::ownerId($i) ?? 0)))->values(),
        ];
    }

    /**
     * One connection and how healthy it is: when its token runs out (it renews by itself while the grant stands),
     * when it was last read, and what came through it today. Never a token.
     *
     * @return array<string,mixed>
     */
    private function row(Integration $connection, ?User $owner = null): array
    {
        $provider = Mailbox::providerOf($connection);
        $own = $this->messagesOf($connection);
        $today = WorkspaceDay::start();
        $expires = $connection->credentials['expires_at'] ?? null;

        return [
            'id' => $connection->uuid,
            'provider' => $provider,
            'address' => $connection->config['address'] ?? null,
            'kind' => Mailbox::isPersonal($connection) ? 'personal' : 'workspace',
            'owner' => $owner ? ['id' => $owner->uuid, 'name' => $owner->name] : null,
            'connected' => Mailbox::usable($connection),
            'status' => $connection->status,
            'needs_reconnect' => Mailbox::needsReconnect($connection),
            'last_error' => $connection->last_error,
            'replies' => (clone $own)->where('direction', MessageDirection::Inbound->value)->count(),
            'sends' => (clone $own)->where('direction', MessageDirection::Outbound->value)->count(),
            'health' => [
                'token_expires_at' => filled($expires) ? Carbon::parse((string) $expires)->toIso8601String() : null,
                // A renewable grant: an expired access token is routine, the next send or read renews it.
                'renewable' => filled($connection->credentials['refresh_token'] ?? null),
                'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
                'next_attempt_at' => $connection->isBackingOff() ? $connection->next_attempt_at?->toIso8601String() : null,
                'failures' => (int) $connection->consecutive_failures,
                'replies_today' => (clone $own)->where('direction', MessageDirection::Inbound->value)->where('created_at', '>=', $today)->count(),
                'bounces_today' => (clone $own)->where('direction', MessageDirection::Outbound->value)->where('failure_code', 'bounced')->where('failed_at', '>=', $today)->count(),
                'sends_today' => (clone $own)->where('direction', MessageDirection::Outbound->value)->where('created_at', '>=', $today)->count(),
            ],
        ];
    }

    /**
     * Email through one connection. A message carries the id of the mailbox it went through or came from; older ones,
     * from before a workspace could have several, belong to the provider's only mailbox.
     *
     * @return Builder<LeadMessage>
     */
    private function messagesOf(Integration $connection): Builder
    {
        $provider = Mailbox::providerOf($connection);
        $only = Integration::where('provider', Mailbox::enum($provider)->value)->count() === 1;

        return LeadMessage::query()->where('channel', MessageChannel::Email->value)->where('provider', $provider)
            ->where(fn ($q) => $q->where('context->mailbox_id', $connection->id)
                ->when($only, fn ($q2) => $q2->orWhereNull('context->mailbox_id')));
    }
}
