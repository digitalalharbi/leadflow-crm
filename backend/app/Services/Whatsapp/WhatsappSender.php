<?php

namespace App\Services\Whatsapp;

use App\Domain\Automation\TemplatePicker;
use App\Domain\Messaging\SendPreflight;
use App\Enums\ActivityType;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Jobs\PollWslaMessageStatus;
use App\Jobs\RetryWhatsappMessage;
use App\Jobs\SendScheduledWhatsappMessage;
use App\Jobs\TransmitWhatsappMessage;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\ProjectFile;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sends a WhatsApp message on behalf of a rep or a rule and records what
 * happened.
 *
 * Every send goes through here, so there is exactly one place that knows the
 * rules: a lead who opted out is never messaged, the message is persisted
 * before we call the provider, and the lead's first-contact timestamp is set
 * the first time anyone actually reaches them.
 *
 * Three kinds of message share that one path — text, an approved template, and
 * a file — because the rules are about the *customer*, not about the shape of
 * what is sent. A template that skipped the opt-out check because it was added
 * later and lived in its own method would be exactly the bug this class exists
 * to prevent.
 */
class WhatsappSender
{
    /**
     * Meta's customer-service window.
     *
     * Free-form messages are allowed only within a day of the customer's last
     * message to us. Outside it Meta answers 131047, and the only thing a
     * business may send is a template it had approved in advance.
     */
    public const WINDOW_HOURS = 24;

    public function __construct(
        private WhatsappManager $manager,
        private WhatsappNumber $numbers,
        private ActivityLogger $activities,
        private TemplateRenderer $renderer,
    ) {}

    /**
     * Whether free text may be sent to this lead right now.
     *
     * Decided from our own record of what they sent, not from asking Meta: the
     * answer is needed before a message is composed, and a failed attempt costs
     * a rate-limit hit and a line in the customer's own record of being
     * contacted.
     */
    public function windowOpen(Lead $lead): bool
    {
        return LeadMessage::inbound()
            ->where('lead_id', $lead->id)
            ->where('channel', MessageChannel::Whatsapp->value)
            ->where('created_at', '>=', now()->subHours(self::WINDOW_HOURS))
            ->exists();
    }

    /**
     * Whether free text may go out, proven: our own record of what the customer sent, or — when that says no and the
     * provider can answer — the provider's own `check-window`. An answer that does not say "open" in a field we
     * recognise, or no answer, is "not proven", and not proven means template only.
     */
    public function windowProven(Lead $lead, Integration $integration, WhatsappProviderInterface $provider, string $to): bool
    {
        if ($this->windowOpen($lead)) {
            return true;
        }

        return $provider instanceof WslaWhatsappProvider
            && $provider->checkWindow($integration, $to)['open'] === true;
    }

    /**
     * An image, video, audio file or document from a project file, sent as a file the customer opens in WhatsApp.
     *
     * Free-form, so it needs the window; the type and size are checked here against WhatsApp's own limits and a file
     * that cannot arrive is refused in words, before a message row exists or anything is uploaded.
     *
     * @throws RuntimeException
     */
    public function sendMedia(Lead $lead, ProjectFile $file, ?string $caption = null, ?User $actor = null, bool $deferred = false, ?string $idempotencyKey = null): LeadMessage
    {
        $mime = (string) ($file->mime ?: 'application/octet-stream');
        $kind = MediaLimits::kindOf($mime);
        $disk = Storage::disk('local');
        $check = MediaLimits::check($kind, $mime, $file->path && $disk->exists((string) $file->path) ? (int) $disk->size((string) $file->path) : 0);

        if (! $check['ok']) {
            throw new RuntimeException($check['reason']);
        }

        if (! $this->manager->providerFor($this->manager->integration()) instanceof SendsMedia) {
            throw new RuntimeException('This WhatsApp connection cannot send images, video or audio.');
        }

        return $this->dispatch($lead, [
            'message_type' => $kind,
            'template_name' => null,
            'body' => $caption ?: $file->name,
        ], SendSpec::media($kind, (string) $file->path, $mime, (string) $file->name, $caption), $actor, $deferred, $idempotencyKey);
    }

    /**
     * @throws RuntimeException when the workspace or the lead cannot be messaged
     */
    public function send(Lead $lead, string $body, ?User $actor = null, ?string $templateName = null, ?int $templateId = null, bool $deferred = false, ?string $idempotencyKey = null): LeadMessage
    {
        return $this->dispatch($lead, [
            'message_type' => $templateName ? 'template' : 'text',
            'template_name' => $templateName,
            'message_template_id' => $templateId,
            'body' => TemplateRenderer::scrub($body),
        ], SendSpec::text(), $actor, $deferred, $idempotencyKey);
    }

    /**
     * Sends one of the workspace's saved messages the way that will work.
     *
     * Inside the customer's window it goes as the saved text. Outside it, the
     * same message goes as the Meta template the workspace registered against
     * it — and if there is none, that is reported rather than attempted,
     * because the attempt would only be refused by Meta and recorded on the
     * customer's history as a failed contact.
     *
     * @throws RuntimeException
     */
    public function sendSaved(Lead $lead, MessageTemplate $template, ?User $actor = null, ?string $bodyOverride = null, bool $deferred = false, ?string $idempotencyKey = null): LeadMessage
    {
        $body = TemplateRenderer::scrub($bodyOverride ?? $this->renderer->render($template->body, $lead, $actor));

        if (trim($body) === '') {
            throw new RuntimeException('The message is empty.');
        }

        /*
         * Free text when it will be accepted: the rep edited it (and an edited
         * message cannot become a template, whose words were fixed when Meta
         * approved them), the window is open, or this is the demo mock, which
         * accepts anything and is reported as unverified for as long as it is
         * the one answering.
         */
        $live = $this->manager->isLive($this->manager->integration());

        if ($bodyOverride !== null || ! $live || $this->windowOpen($lead)) {
            return $this->send($lead, $body, $actor, $template->name, $template->id, $deferred, $idempotencyKey);
        }

        if (blank($template->meta_template_name)) {
            throw new RuntimeException(
                'This conversation is outside WhatsApp\'s 24-hour window, and this message has no approved template to start it with.',
            );
        }

        // Registered, but Meta has not approved it (or refused it): sending would only be refused and recorded
        // on the customer's history as a failed contact.
        if (! $template->canStartConversation()) {
            throw new RuntimeException(
                "This conversation is outside WhatsApp's 24-hour window, and this message's template is not approved by Meta yet ({$template->approval_status}).",
            );
        }

        return $this->sendTemplate($lead, $template, $actor, $body, [], $deferred, $idempotencyKey);
    }

    /**
     * @throws RuntimeException
     */
    private function sendTemplate(Lead $lead, MessageTemplate $template, ?User $actor, string $previewBody, array $extra = [], bool $deferred = false, ?string $idempotencyKey = null): LeadMessage
    {
        $values = $this->renderer->values($lead, $actor, null, $extra);
        $parameters = [];

        foreach ((array) $template->meta_parameters as $key) {
            $value = $values[$key] ?? null;

            /*
             * Refused rather than filled in with a blank.
             *
             * Meta rejects an empty parameter outright, so the alternative is a
             * send that fails with a code nobody here can read. A lead with no
             * usable name is a reason this particular template cannot go to
             * them, and the sentence says so.
             */
            if (blank($value)) {
                throw new RuntimeException(
                    "This template needs the lead's {$key}, and this lead does not have one.",
                );
            }

            $parameters[] = (string) $value;
        }

        return $this->dispatch($lead, [
            'message_type' => 'template',
            'template_name' => $template->meta_template_name,
            'message_template_id' => $template->id,
            // What the template says, for the conversation view. The words Meta
            // actually sent are the ones it approved, which we do not hold.
            'body' => $previewBody,
        ], SendSpec::template(
            $template->meta_template_name,
            $template->meta_language ?: 'ar',
            $parameters,
        ), $actor, $deferred, $idempotencyKey);
    }

    /**
     * Sends a project file as an attachment.
     *
     * Needs the window open: a document is a free-form message, and Meta has no
     * template shape for one. Outside the window the caller sends the link in
     * an approved template instead.
     *
     * @throws RuntimeException
     */
    /**
     * A project file, the way that will reach a lead today.
     *
     * Inside the customer's window it goes as the document itself. Outside it
     * — every brand-new lead, since nobody has written to us yet — a document
     * is refused by Meta, so the link goes in the workspace's approved
     * "brochure" message instead. Without one, that is said plainly.
     *
     * @throws RuntimeException
     */
    public function sendFile(Lead $lead, ProjectFile $file, string $url, ?User $actor = null, ?string $idempotencyKey = null): LeadMessage
    {
        $live = $this->manager->isLive($this->manager->integration());

        if (! $live || $this->windowOpen($lead)) {
            return $this->sendDocument($lead, $file, $url, $actor, $idempotencyKey);
        }

        $template = app(TemplatePicker::class)->pick($lead, 'whatsapp', 'brochure');

        if (! $template || ! $template->canStartConversation()) {
            throw new RuntimeException('This lead has not written to us yet, so a file can only go in an approved brochure template — and there is none.');
        }

        $preview = $this->renderer->render($template->body, $lead, $actor, null, ['link' => $url]);

        return $this->sendTemplate($lead, $template, $actor, $preview, ['link' => $url], false, $idempotencyKey);
    }

    public function sendDocument(Lead $lead, ProjectFile $file, ?string $caption = null, ?User $actor = null, ?string $idempotencyKey = null): LeadMessage
    {
        return $this->dispatch($lead, [
            'message_type' => 'document',
            'template_name' => null,
            'body' => $caption ?: $file->name,
        ], SendSpec::document(
            (string) $file->path,
            (string) ($file->mime ?: 'application/octet-stream'),
            (string) $file->name,
            $caption,
        ), $actor, false, $idempotencyKey);
    }

    /**
     * Whether free text will be accepted at a later moment: the customer's last message must be less than a
     * day old at that time. A window that is open now says nothing about tomorrow.
     */
    public function windowOpenAt(Lead $lead, \DateTimeInterface $at): bool
    {
        return LeadMessage::inbound()
            ->where('lead_id', $lead->id)
            ->where('channel', MessageChannel::Whatsapp->value)
            ->where('created_at', '>=', Carbon::instance($at)->subHours(self::WINDOW_HOURS))
            ->exists();
    }

    /**
     * Writes a message down to be sent later, by a rep, at a time they chose.
     *
     * Everything that can be known now is refused now, so the rep is told at the moment of scheduling and not
     * after the hour passed: a customer who opted out, a number nobody can reach, a time when WhatsApp would
     * refuse free text and no approved template can start the conversation. What can only be known then —
     * an opt-out in between, a window that closed — is checked again when the time comes.
     *
     * @throws RuntimeException
     */
    public function schedule(Lead $lead, \DateTimeInterface $at, ?string $body, ?MessageTemplate $template, ?User $actor = null): LeadMessage
    {
        $integration = $this->manager->integration();

        if (! $this->manager->canSend($integration)) {
            throw new RuntimeException('WhatsApp is not connected for this workspace.');
        }

        if (! $lead->acceptsWhatsapp()) {
            throw new RuntimeException('This lead has asked not to receive WhatsApp messages.');
        }

        if (! $this->numbers->forLead($lead)) {
            throw new RuntimeException('This lead has no usable phone number.');
        }

        // What the rep edited goes as text; a saved message left as it is can still start a conversation as its template.
        $saved = $template !== null && $body === null;
        $text = TemplateRenderer::scrub($saved ? $this->renderer->render($template->body, $lead, $actor) : (string) $body);

        if (trim($text) === '') {
            throw new RuntimeException('The message is empty.');
        }

        $live = $this->manager->isLive($integration);

        if ($live && ! $this->windowOpenAt($lead, $at)) {
            if (! $saved) {
                throw new RuntimeException('At that time the conversation will be outside WhatsApp\'s 24-hour window. Only an approved template can start it.');
            }

            if (blank($template->meta_template_name) || ! $template->canStartConversation()) {
                throw new RuntimeException('At that time the conversation will be outside WhatsApp\'s 24-hour window, and this message has no approved template to start it with.');
            }
        }

        $message = LeadMessage::create([
            'lead_id' => $lead->id,
            'user_id' => $actor?->id,
            'direction' => MessageDirection::Outbound,
            'channel' => MessageChannel::Whatsapp,
            'provider' => $this->manager->providerFor($integration)->key(),
            'integration_id' => $integration?->id,
            'log_reference' => self::reference(),
            'message_type' => 'text',
            'template_name' => $template?->name,
            'message_template_id' => $template?->id,
            'body' => $text,
            'status' => MessageStatus::Pending,
            'attempts' => 0,
            'scheduled_for' => $at,
            'send_spec' => ['kind' => SendSpec::TEXT, 'scheduled_mode' => $saved ? 'saved' : 'text'],
        ]);

        SendScheduledWhatsappMessage::dispatch($message->id)->delay($at);

        return $message->refresh();
    }

    /**
     * Takes back a message that is still waiting for its time. Only a person's own scheduled message, only before it left.
     */
    public function cancelScheduled(LeadMessage $message): bool
    {
        return LeadMessage::query()
            ->whereKey($message->id)
            ->where('channel', MessageChannel::Whatsapp->value)
            ->where('status', MessageStatus::Pending->value)
            ->where('scheduled_for', '>', now())
            ->update([
                'status' => MessageStatus::Failed->value,
                'failed_at' => now(),
                'failure_code' => 'cancelled',
                'failure_reason' => 'أُلغي قبل موعد إرساله',
            ]) === 1;
    }

    /**
     * The scheduled message's time has come: look at the world again, then send it the way that will work.
     *
     * Returns false when it was not due or was no longer pending (a job delivered twice sends once).
     */
    public function deliverScheduled(LeadMessage $message, Lead $lead): bool
    {
        if ($message->status !== MessageStatus::Pending || $message->attempts > 0 || $message->scheduled_for === null || $message->scheduled_for->isFuture()) {
            return false;
        }

        $fail = function (string $code, string $reason) use ($message) {
            $message->forceFill(['status' => MessageStatus::Failed, 'failed_at' => now(), 'failure_code' => $code, 'failure_reason' => $reason])->save();

            return true;
        };

        // The connection that took it when it was scheduled, never whichever one the workspace holds by now.
        $integration = $this->manager->integrationFor($message);

        if (! $this->manager->canSend($integration)) {
            return $fail('not_connected', 'WhatsApp is no longer connected for this workspace.');
        }

        if (! $lead->acceptsWhatsapp()) {
            return $fail('opted_out', 'This lead asked not to receive WhatsApp messages.');
        }

        $to = $this->numbers->forLead($lead);

        if (! $to) {
            return $fail('no_phone', 'This lead has no usable phone number.');
        }

        $provider = $this->manager->providerFor($integration);
        $spec = SendSpec::text();

        if ($this->manager->isLive($integration) && ! $this->windowOpen($lead)) {
            $template = $message->message_template_id && ($message->send_spec['scheduled_mode'] ?? null) === 'saved'
                ? MessageTemplate::query()->find($message->message_template_id)
                : null;

            if (! $template || blank($template->meta_template_name) || ! $template->canStartConversation()) {
                return $fail('window_closed', 'The conversation is outside WhatsApp\'s 24-hour window, and no approved template can start it.');
            }

            $values = $this->renderer->values($lead, $message->user_id ? User::find($message->user_id) : null);
            $parameters = [];

            foreach ((array) $template->meta_parameters as $key) {
                if (blank($values[$key] ?? null)) {
                    return $fail('missing_parameter', "This template needs the lead's {$key}, and this lead does not have one.");
                }

                $parameters[] = (string) $values[$key];
            }

            $spec = SendSpec::template($template->meta_template_name, $template->meta_language ?: 'ar', $parameters);
            $message->forceFill(['message_type' => 'template', 'template_name' => $template->meta_template_name]);
        }

        // The recipe is stored first, so a transient failure retried a minute later is the same message.
        $message->forceFill(['send_spec' => $spec])->save();

        $this->transmit($message, $lead, $integration, $provider, $to, $spec, $message->user_id ? User::find($message->user_id) : null);

        return true;
    }

    /**
     * The one path every kind of message takes.
     *
     * With `$deferred` the message is only written down (an outbox row) and a job transmits it: nothing reaches a
     * provider inside the request or the listener that asked. With an `$idempotencyKey` the same intention asked twice
     * is one row and one send; the second call gets the first message back.
     *
     * @param  array{message_type:string,template_name:?string,message_template_id?:?int,body:string}  $attributes
     * @param  array<string,mixed>  $spec
     *
     * @throws RuntimeException
     */
    private function dispatch(Lead $lead, array $attributes, array $spec, ?User $actor, bool $deferred = false, ?string $idempotencyKey = null): LeadMessage
    {
        if ($idempotencyKey !== null && ($existing = LeadMessage::query()->where('idempotency_key', $idempotencyKey)->first())) {
            return $existing;
        }

        $integration = $this->manager->integration();

        if (! $this->manager->canSend($integration)) {
            throw new RuntimeException('WhatsApp is not connected for this workspace.');
        }

        if (! $lead->acceptsWhatsapp()) {
            throw new RuntimeException('This lead has asked not to receive WhatsApp messages.');
        }

        /*
         * Per conversation, not per user: the global API limiter would let one
         * rep send a message a second to the same person, which is how a
         * tenant's WhatsApp number gets reported — and a reported number ends
         * the channel for them, not for us.
         */
        $perMinute = (int) config('integrations.whatsapp.messages_per_lead_per_minute');

        // WSLA's own ceiling, when the platform owner set one for it: it replaces the general one for a WSLA workspace only.
        if ($this->manager->usesWsla($integration) && config('services.wsla.messages_per_lead_per_minute') !== null) {
            $perMinute = (int) config('services.wsla.messages_per_lead_per_minute');
        }

        if ($perMinute > 0 && RateLimiter::tooManyAttempts($key = 'wa-send:'.$lead->id, $perMinute)) {
            throw new RuntimeException('Too many messages to this lead. Wait a moment before sending again.');
        }

        // One rule for every path: the shared normaliser, then "can this be a WhatsApp number at all".
        $to = $this->numbers->forLead($lead);

        if (! $to) {
            throw new RuntimeException('This lead has no usable phone number.');
        }

        // A double tap by a person: the same words to the same customer a moment ago. Automation has its own guardrails.
        if ($actor !== null && SendPreflight::justSent($lead, 'whatsapp', (string) $attributes['body'])) {
            throw new RuntimeException('The same message was just sent to this lead.');
        }

        $provider = $this->manager->providerFor($integration);

        /*
         * Free-form text and files need the customer's window open.
         *
         * Checked here and not left to Meta, because a refused attempt is not
         * free: it is a rate-limit hit, and a line on the customer's history
         * that says they were contacted and the contact failed.
         *
         * The window must be proven (our record, or the provider's own answer).
         * Applied to the live provider and to files, and not to the demo mock's
         * plain text: the mock is what lets a prospect watch a message "send" on
         * a fresh lead, and the integration is reported as unverified for exactly
         * as long as it is the one answering.
         */
        $kind = $spec['kind'] ?? SendSpec::TEXT;

        $needsWindow = in_array($kind, [SendSpec::DOCUMENT, SendSpec::MEDIA], true)
            || ($kind === SendSpec::TEXT && $this->manager->registry()->can($provider->key(), 'window_enforced'));

        if ($needsWindow && ! $this->windowProven($lead, $integration, $provider, $to)) {
            throw new RuntimeException(
                'This conversation is outside WhatsApp\'s 24-hour window, or the window cannot be proven. Only an approved template can start it.',
            );
        }

        if ($perMinute > 0) {
            RateLimiter::hit($key, 60);
        }

        /*
         * Written before the call, not after. If the provider accepts the
         * message and we then fail to record it, the customer has been
         * contacted and the CRM says otherwise — the one inconsistency that
         * matters here. It also carries the connection that will send it, so
         * a later question about it goes to that connection and no other.
         */
        try {
            $message = LeadMessage::create([
                'lead_id' => $lead->id,
                'user_id' => $actor?->id,
                'direction' => MessageDirection::Outbound,
                'channel' => MessageChannel::Whatsapp,
                'provider' => $provider->key(),
                'integration_id' => $integration->id,
                'idempotency_key' => $idempotencyKey,
                'log_reference' => self::reference($idempotencyKey),
                'message_type' => $attributes['message_type'],
                'template_name' => $attributes['template_name'],
                'message_template_id' => $attributes['message_template_id'] ?? null,
                'body' => $attributes['body'],
                'status' => MessageStatus::Pending,
                // The recipe, so a retry is the same message and not merely the
                // same words.
                'send_spec' => $spec,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Two workers asked for the same intention at once: the other one's row is the message.
            if ($idempotencyKey !== null && ($existing = LeadMessage::query()->where('idempotency_key', $idempotencyKey)->first())) {
                return $existing;
            }

            throw $e;
        }

        if ($deferred) {
            TransmitWhatsappMessage::dispatch($message->id)->afterCommit();

            return $message->refresh();
        }

        return $this->transmit($message, $lead, $integration, $provider, $to, $spec, $actor);
    }

    /**
     * The outbox worker's entry: sends a deferred message, once.
     *
     * The message is claimed with one conditional UPDATE before anything is called, so a job delivered twice, two
     * workers, or a restart after the claim cannot send it again. It goes through the connection written on the row —
     * if that connection is gone, switched to another provider or disconnected, the message fails here and is never
     * handed to whatever the workspace holds today.
     */
    public function transmitQueued(LeadMessage $message, Lead $lead): void
    {
        $fail = function (string $code, string $reason) use ($message) {
            $message->forceFill(['status' => MessageStatus::Failed, 'failed_at' => now(), 'claimed_at' => null, 'failure_code' => $code, 'failure_reason' => $reason])->save();
        };

        if ($message->status !== MessageStatus::Pending || $message->attempts > 0 || $message->claimed_at !== null || $message->unknown_outcome_at !== null) {
            return;
        }

        $integration = $this->manager->integrationFor($message);

        if (! $integration || ! $this->manager->canSend($integration)) {
            $fail('not_connected', 'The WhatsApp connection this message was written for is no longer connected.');

            return;
        }

        $provider = $this->manager->providerFor($integration);

        if ($provider->key() !== $message->provider) {
            $fail('channel_changed', 'The workspace changed its WhatsApp provider after this message was written; it was not sent.');

            return;
        }

        if (! $lead->acceptsWhatsapp()) {
            $fail('opted_out', 'This lead asked not to receive WhatsApp messages.');

            return;
        }

        $to = $this->numbers->forLead($lead);

        if (! $to) {
            $fail('no_phone', 'This lead has no usable phone number.');

            return;
        }

        $actor = $message->user_id ? User::find($message->user_id) : null;

        $this->transmit($message, $lead, $integration, $provider, $to, (array) ($message->send_spec ?? SendSpec::text()), $actor);
    }

    /**
     * Hands a written message to the provider and records what came of it.
     *
     * Shared by the immediate path, the outbox and a message that waited for its time: one place decides what a
     * failure, a transient failure, an unknown outcome and an acceptance mean, so none of them can behave differently.
     *
     * @param  array<string,mixed>  $spec
     */
    private function transmit(LeadMessage $message, Lead $lead, Integration $integration, WhatsappProviderInterface $provider, string $to, array $spec, ?User $actor): LeadMessage
    {
        $attributes = ['body' => (string) $message->body, 'message_type' => $message->message_type];

        /*
         * Claimed before the call, atomically. A worker that dies between here and the answer leaves `claimed_at` set,
         * which is how the sweep finds a message nobody can vouch for, instead of sending it again.
         */
        $claimed = LeadMessage::withoutGlobalScopes()
            ->whereKey($message->id)
            ->where('status', MessageStatus::Pending->value)
            ->whereNull('claimed_at')
            ->whereNull('unknown_outcome_at')
            ->update(['claimed_at' => now(), 'attempts' => 1]);

        if ($claimed !== 1) {
            return $message->refresh();
        }

        $message->forceFill(['claimed_at' => now(), 'attempts' => 1])->syncOriginal();

        $result = SendSpec::run($provider, $integration, $to, $spec, $attributes['body']);

        if (! $result->accepted) {
            /*
             * The provider may have taken it: not retried, not moved to another channel, not called failed. A person
             * settles it from the provider's own record.
             */
            if (SendFailure::isUnknownOutcome($result->failureCode)) {
                UnknownOutcome::record($message, (string) $result->failureReason, $result->payload);

                return $message->refresh();
            }

            /*
             * A failure that describes the attempt rather than the message
             * is worth trying again: the network never connected, or the
             * provider answered 429 or 503. The message stays pending and a
             * job carries it, so the rep is told "sending" rather than
             * "failed" for something that is about to succeed.
             *
             * Not retried inline: the rep's request has to come back now, and
             * waiting out a backoff inside it would hold the browser.
             */
            if (SendFailure::isTransient($result->failureCode)) {
                $message->forceFill([
                    'status' => MessageStatus::Pending,
                    'claimed_at' => null,
                    'failure_code' => $result->failureCode,
                    'failure_reason' => $result->failureReason,
                    'provider_payload' => $result->payload ?: null,
                ])->save();

                RetryWhatsappMessage::dispatch($message->id)
                    ->delay(RetryWhatsappMessage::delayFor(1, (int) ($result->payload['retry_after'] ?? 0)));

                return $message;
            }

            $message->forceFill([
                'status' => MessageStatus::Failed,
                'failed_at' => now(),
                'claimed_at' => null,
                'failure_code' => $result->failureCode,
                'failure_reason' => $result->failureReason,
                'provider_payload' => $result->payload ?: null,
            ])->save();

            return $message;
        }

        DB::transaction(function () use ($lead, $message, $result, $actor, $attributes) {
            $message->forceFill([
                'status' => MessageStatus::Sent,
                'sent_at' => now(),
                'claimed_at' => null,
                'provider_message_id' => $result->providerMessageId,
                'provider_payload' => $result->payload ?: null,
            ])->save();

            // WSLA does not call us back with receipts; we ask it.
            PollWslaMessageStatus::begin($message);

            $lead->forceFill([
                'last_contact_at' => now(),
                'first_contact_at' => $lead->first_contact_at ?? now(),
            ])->saveQuietly();

            $this->activities->log(
                $lead,
                ActivityType::WhatsappSent,
                $actor,
                Str::limit($attributes['body'], 140),
                ['message_uuid' => $message->uuid, 'kind' => $attributes['message_type']],
            );
        });

        return $message->refresh();
    }

    /** The reference a person and a provider ticket can quote: stable for one intention, short, no customer data. */
    public static function reference(?string $idempotencyKey = null): string
    {
        return 'WAM-'.strtoupper($idempotencyKey !== null ? substr(sha1($idempotencyKey), 0, 12) : Str::random(12));
    }
}
