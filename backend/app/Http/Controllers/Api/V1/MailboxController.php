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
use App\Services\AuditLogger;
use App\Services\Email\EmailManager;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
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

        return ApiResponse::success($this->present());
    }

    public function authorizeUrl(Request $request, string $provider)
    {
        $this->authorize('create', Integration::class);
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
            'issued' => now()->timestamp,
            'nonce' => $nonce,
        ]);

        return ApiResponse::success(['url' => $this->oauth->authorizeUrl($provider, $state, $challenge)]);
    }

    public function disconnect(Request $request, string $provider)
    {
        $this->authorize('create', Integration::class);
        abort_unless(Mailbox::supports($provider), 404);

        $connection = Integration::where('provider', Mailbox::enum($provider)->value)->first();

        if ($connection) {
            $this->oauth->revoke($connection);
            $this->audit->log('mailbox.disconnected', $request->user(), $connection, ['provider' => $provider]);
        }

        return ApiResponse::success($this->present(), 'Disconnected.');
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

        $connection = Integration::where('provider', Mailbox::enum($provider)->value)->first();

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

        $connection = Integration::where('provider', Mailbox::enum($provider)->value)->first();

        if (! $connection || $connection->status !== Integration::CONNECTED) {
            return ApiResponse::error('Connect the mailbox first.', ['provider' => ['mailbox.not_connected']], 422);
        }

        $result = app(MailboxInbox::class)->sync($connection);

        return $result['failed'] === null
            ? ApiResponse::success($result)
            : ApiResponse::error('The mailbox could not be read.', ['provider' => ['mailbox.'.$result['failed']]], 422);
    }

    /** @return array<string,mixed> */
    private function present(): array
    {
        $active = $this->email->mailbox();
        $rows = [];

        foreach (Mailbox::PROVIDERS as $provider) {
            $connection = Integration::where('provider', Mailbox::enum($provider)->value)->first();
            $connected = $connection !== null && filled($connection->credentials['refresh_token'] ?? null);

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
                'replies' => $connected ? LeadMessage::where('channel', MessageChannel::Email->value)->where('direction', MessageDirection::Inbound->value)->where('provider', $provider)->count() : 0,
                'sends' => $connected ? LeadMessage::where('channel', MessageChannel::Email->value)->where('direction', MessageDirection::Outbound->value)->where('provider', $provider)->count() : 0,
            ];
        }

        return ['providers' => $rows, 'active' => $active ? Mailbox::providerOf($active) : null];
    }
}
