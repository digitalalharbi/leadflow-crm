<?php

namespace App\Domain\Messaging;

use App\Domain\Automation\Guardrails;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\User;
use App\Services\Email\EmailManager;
use App\Services\Email\EmailSender;
use App\Services\Leads\PhoneNormalizer;
use App\Services\Whatsapp\SendSpec;
use App\Services\Whatsapp\TemplateRenderer;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WhatsappSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * What a person is told before pressing send: every rule the sender will apply, read without sending anything.
 *
 * The senders refuse in their own words when a rule holds; this reads the same rules ahead of time so the composer can
 * say "this will not go, and why" while the rep is still writing, rather than after the press. It never decides on its
 * own: a `block` here is a refusal the sender would also give, and the sender still checks at the moment of sending.
 *
 * Levels: `ok` (nothing to say), `warn` (goes, but a person should look), `block` (will be refused). Quiet hours are a
 * warning for a person (a rep making a decision) and a deferral for automation, which has its own guardrails.
 */
class SendPreflight
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const BLOCK = 'block';

    /** The same words to the same customer, written by a person, inside this many minutes: a double tap, not a decision. */
    public const DOUBLE_TAP_MINUTES = 2;

    /** The same words again within this many hours is worth a second look, never a refusal. */
    public const REPEAT_HOURS = 24;

    public function __construct(
        private WhatsappManager $whatsapp,
        private WhatsappSender $sender,
        private EmailManager $email,
        private Guardrails $guardrails,
        private TemplateRenderer $renderer,
        private PhoneNormalizer $phones,
    ) {}

    /**
     * @param  'whatsapp'|'email'  $channel
     * @param  string|null  $kind  how it would leave on WhatsApp (a saved template goes as itself, text needs the window)
     * @param  bool  $retry  the message already exists: the duplicate rules are about a new write, not about this one
     * @return array{can_send:bool, checks:list<array{key:string, level:string, detail?:mixed}>}
     */
    public function check(Lead $lead, string $channel, ?string $body = null, ?User $actor = null, bool $asTemplate = false, ?Carbon $at = null, bool $retry = false, ?string $kind = null, ?string $subject = null): array
    {
        $checks = $channel === 'email'
            ? $this->email($lead, $body, $actor, $at, $retry, $subject)
            : $this->whatsapp($lead, $body, $actor, $asTemplate, $at, $retry, $kind);

        if ($body !== null && trim($body) !== '' && ($dropped = $this->renderer->dropped($body, $lead, $actor)) !== []) {
            $checks[] = ['key' => 'placeholders', 'level' => self::WARN, 'detail' => array_values($dropped)];
        }

        return [
            'can_send' => collect($checks)->doesntContain(fn (array $c) => $c['level'] === self::BLOCK),
            'checks' => $checks,
        ];
    }

    /**
     * Whether a person already sent exactly this to this customer a moment ago.
     *
     * One definition, read by the senders (to refuse) and by the preflight (to say so first).
     */
    public static function justSent(Lead $lead, string $channel, string $body, ?string $subject = null): bool
    {
        return self::sentWithin($lead, $channel, $body, now()->subMinutes(self::DOUBLE_TAP_MINUTES), humansOnly: true, subject: $subject);
    }

    private static function sentWithin(Lead $lead, string $channel, string $body, Carbon $since, bool $humansOnly = false, ?string $subject = null): bool
    {
        $query = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('channel', $channel)
            ->where('direction', MessageDirection::Outbound->value)
            ->where('status', '!=', MessageStatus::Failed->value)
            ->where('body', $body)
            ->where('created_at', '>=', $since);

        // An email is its subject and its body: the same body under another subject is another email.
        if ($subject !== null) {
            $query->where('subject', Str::limit(trim($subject), 250, ''));
        }

        if ($humansOnly) {
            $query->whereNotNull('user_id');
        }

        return $query->exists();
    }

    /** @return list<array{key:string, level:string, detail?:mixed}> */
    private function whatsapp(Lead $lead, ?string $body, ?User $actor, bool $asTemplate, ?Carbon $at, bool $retry, ?string $kind): array
    {
        $checks = [];
        $integration = $this->whatsapp->integration();
        $connected = $this->whatsapp->canSend($integration);
        $checks[] = ['key' => 'connected', 'level' => $connected ? self::OK : self::BLOCK];

        $hasPhone = (bool) ($lead->phone_normalized ?: $this->phones->normalize((string) $lead->phone));
        $checks[] = ['key' => 'contact', 'level' => $hasPhone ? self::OK : self::BLOCK];
        $checks[] = ['key' => 'opt_out', 'level' => $lead->acceptsWhatsapp() ? self::OK : self::BLOCK];

        // Free text and files need the customer's window; a saved template may open one. The mock keeps its demo leniency.
        $live = $connected && $this->whatsapp->registry()->can($this->whatsapp->providerFor($integration)->key(), 'window_enforced');
        $freeText = ! $asTemplate && ($kind === null || in_array($kind, [SendSpec::TEXT, SendSpec::DOCUMENT], true));
        $moment = $at ?? now();
        $open = $at !== null ? $this->sender->windowOpenAt($lead, $at) : $this->sender->windowOpen($lead);
        $checks[] = ['key' => 'window', 'level' => ! $live || $open ? self::OK : ($freeText ? self::BLOCK : self::WARN)];

        $perMinute = (int) config('integrations.whatsapp.messages_per_lead_per_minute');
        $burst = $perMinute > 0 && RateLimiter::tooManyAttempts('wa-send:'.$lead->id, $perMinute);
        $checks[] = ['key' => 'burst', 'level' => $burst ? self::BLOCK : self::OK];

        $checks[] = $this->quiet($lead, $moment);

        if (! $retry && $body !== null && trim($body) !== '') {
            $checks[] = $this->repeat($lead, MessageChannel::Whatsapp->value, $this->renderer->render($body, $lead, $actor), $actor);
        }

        return $checks;
    }

    /** @return list<array{key:string, level:string, detail?:mixed}> */
    private function email(Lead $lead, ?string $body, ?User $actor, ?Carbon $at, bool $retry, ?string $subject): array
    {
        $checks = [];
        $checks[] = ['key' => 'contact', 'level' => filled($lead->email) ? self::OK : self::BLOCK];
        $checks[] = ['key' => 'opt_out', 'level' => $lead->email_opt_out_at === null ? self::OK : self::BLOCK];
        $checks[] = ['key' => 'bounced', 'level' => $lead->email_bounced_at === null ? self::OK : self::BLOCK];

        $recent = LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->where('channel', MessageChannel::Email->value)
            ->where('direction', MessageDirection::Outbound->value)
            ->where('created_at', '>=', now()->subMinutes(EmailSender::BURST_MINUTES))
            ->count();
        $checks[] = ['key' => 'burst', 'level' => ! $retry && $recent >= EmailSender::BURST ? self::BLOCK : self::OK];

        $checks[] = $this->quiet($lead, $at ?? now());

        if (! $retry && $body !== null && trim($body) !== '') {
            $checks[] = $this->repeat($lead, MessageChannel::Email->value, $this->renderer->render($body, $lead, $actor), $actor, $subject === null ? null : $this->renderer->render($subject, $lead, $actor));
        }

        return $checks;
    }

    /** @return array{key:string, level:string, detail?:mixed} */
    private function quiet(Lead $lead, Carbon $at): array
    {
        $until = $this->guardrails->quietUntil($lead, $at);

        return $until === null
            ? ['key' => 'quiet_hours', 'level' => self::OK]
            : ['key' => 'quiet_hours', 'level' => self::WARN, 'detail' => $until->toIso8601String()];
    }

    /** @return array{key:string, level:string} */
    private function repeat(Lead $lead, string $channel, string $body, ?User $actor, ?string $subject = null): array
    {
        if ($actor !== null && self::justSent($lead, $channel, $body, $subject)) {
            return ['key' => 'duplicate', 'level' => self::BLOCK];
        }

        return ['key' => 'duplicate', 'level' => self::sentWithin($lead, $channel, $body, now()->subHours(self::REPEAT_HOURS), subject: $subject) ? self::WARN : self::OK];
    }
}
