<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Automation\ConsentSignals;
use App\Domain\Messaging\SendPreflight;
use App\Enums\ActivityType;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Events\LeadSignal;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadMessageResource;
use App\Jobs\RetryWhatsappMessage;
use App\Jobs\SendEmailMessage;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Services\AuditLogger;
use App\Services\Leads\ActivityLogger;
use App\Services\Whatsapp\TemplateRenderer;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WhatsappSender;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The conversation on a lead: reading it, and adding to it.
 *
 * Deliberately not an inbox. There is no cross-lead view, no unread counter and
 * no assignment from a conversation — a rep works a lead, and the conversation
 * is part of that lead.
 */
class LeadMessageController extends Controller
{
    public function __construct(
        private WhatsappSender $sender,
        private WhatsappManager $manager,
        private TemplateRenderer $renderer,
        private ActivityLogger $activities,
        private AuditLogger $audit,
        private SendPreflight $preflight,
    ) {}

    public function index(Request $request, string $uuid)
    {
        $lead = $this->lead($uuid);
        $this->authorize('view', $lead);
        // A window for outsiders, not the conversations: those carry contact details the window does not show.
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        // Paginated from the newest end: a long conversation must not make the
        // lead screen slower to open than a short one.
        $messages = $lead->messages()
            ->with('user:id,uuid,name')
            ->latest('id')
            // Floored as well as capped: the query builder silently ignores a
            // negative limit, so `per_page=-1` emitted no LIMIT at all and
            // returned a year of conversation in one response.
            ->paginate(max(1, min((int) $request->input('per_page', 30), 100)));

        return ApiResponse::paginated($messages, LeadMessageResource::class);
    }

    public function store(Request $request, string $uuid)
    {
        $lead = $this->lead($uuid);
        $this->authorize('update', $lead);

        $data = $request->validate([
            'body' => ['required_without:template_uuid', 'nullable', 'string', 'max:'.config('services.whatsapp.max_body_length')],
            'template_uuid' => ['nullable', 'uuid'],
            // Written now, sent then: the same limits as an email's.
            'scheduled_for' => ['nullable', 'date', 'after:now', 'before:+90 days'],
        ]);

        $template = null;

        if (filled($data['template_uuid'] ?? null)) {
            $template = MessageTemplate::where('uuid', $data['template_uuid'])->active()->first();

            if (! $template) {
                return ApiResponse::error('That template is no longer available.', null, 422);
            }
        }

        // A rep may edit a template before sending; what they typed wins. It is filled in like a saved message: a
        // placeholder typed or left in an edited draft is never a customer's to read.
        $override = filled($data['body'] ?? null) ? $this->renderer->render($data['body'], $lead, $request->user()) : null;

        if ($override === '') {
            return ApiResponse::error('The message is empty.', null, 422);
        }

        if ($override === null && $template === null) {
            return ApiResponse::error('The message is empty.', null, 422);
        }

        if (filled($data['scheduled_for'] ?? null)) {
            try {
                $message = $this->sender->schedule($lead, Carbon::parse($data['scheduled_for']), $override, $template, $request->user());
            } catch (RuntimeException $e) {
                return ApiResponse::error($e->getMessage(), null, 422);
            }

            return ApiResponse::created(['message' => new LeadMessageResource($message->load('user:id,uuid,name'))], 'Message scheduled.');
        }

        try {
            /*
             * A saved message the rep did not edit goes the way that will work:
             * as text inside the customer's window, as the approved template
             * outside it. Free text the rep typed is free text, and is refused
             * with the reason when the window is shut.
             */
            $message = ($template !== null && $override === null)
                ? $this->sender->sendSaved($lead, $template, $request->user())
                : $this->sender->send($lead, (string) $override, $request->user(), $template?->name, $template?->id);
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), null, 422);
        }

        return ApiResponse::created(
            ['message' => new LeadMessageResource($message->load('user:id,uuid,name'))],
            $message->status->value === 'failed' ? 'WhatsApp could not deliver this message.' : 'Message sent.',
        );
    }

    /** Take back a WhatsApp message that is still waiting for its time. */
    public function cancel(string $uuid, string $message)
    {
        $lead = $this->lead($uuid);
        $this->authorize('update', $lead);

        $row = LeadMessage::query()->where('uuid', $message)->where('lead_id', $lead->id)->first();

        return $row && $this->sender->cancelScheduled($row)
            ? ApiResponse::noContent()
            : ApiResponse::error('This message is no longer waiting to be sent.', null, 422);
    }

    /** The most a person may press "try again" on one message: past that it is not a blip, it is a cause to fix. */
    public const MANUAL_RETRIES = 3;

    /**
     * Every rule the sender would apply, read before anything is sent, so the composer can say what will not go and why.
     * Writes nothing and sends nothing.
     */
    public function preflight(Request $request, string $uuid)
    {
        $lead = $this->lead($uuid);
        $this->authorize('update', $lead);
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        $data = $request->validate([
            'channel' => ['required', 'in:whatsapp,email'],
            'subject' => ['nullable', 'string', 'max:250'],
            'body' => ['nullable', 'string', 'max:20000'],
            'template_uuid' => ['nullable', 'uuid'],
            'scheduled_for' => ['nullable', 'date', 'before:+90 days'],
        ]);

        $template = filled($data['template_uuid'] ?? null)
            ? MessageTemplate::where('uuid', $data['template_uuid'])->where('channel', $data['channel'])->active()->first()
            : null;

        if (filled($data['template_uuid'] ?? null) && ! $template) {
            return ApiResponse::error('That template is no longer available.', null, 422);
        }

        $body = filled($data['body'] ?? null) ? (string) $data['body'] : $template?->body;
        $at = filled($data['scheduled_for'] ?? null) ? Carbon::parse($data['scheduled_for']) : null;
        // A saved message left as written goes the way that will work outside the window: as its approved template.
        $asTemplate = $template !== null && ! filled($data['body'] ?? null);

        return ApiResponse::success($this->preflight->check($lead, $data['channel'], $body, $request->user(), $asTemplate, $at, subject: $data['subject'] ?? $template?->subject));
    }

    /**
     * A person sends a failed message again.
     *
     * The same row, the same words, the same recipe; it goes back through the sender's own retry job, which checks again
     * that the customer has not opted out and that the channel is still connected. Refused here when a rule the sender
     * would apply still holds, so pressing it again cannot do what the first press could not.
     */
    public function retry(Request $request, string $uuid, string $message)
    {
        $lead = $this->lead($uuid);
        $this->authorize('update', $lead);

        $row = LeadMessage::query()
            ->where('uuid', $message)->where('lead_id', $lead->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->firstOrFail();

        if ($row->status !== MessageStatus::Failed) {
            return ApiResponse::error('Only a failed message can be sent again.', null, 422);
        }

        $tries = (int) ($row->context['manual_retries'] ?? 0);

        if ($tries >= self::MANUAL_RETRIES) {
            return ApiResponse::error('This message was tried again several times. Fix the cause, then write it again.', null, 422);
        }

        $channel = $row->channel->value;
        $spec = (array) $row->send_spec;
        $check = $this->preflight->check($lead, $channel, null, $request->user(), retry: true, kind: $channel === 'whatsapp' ? (string) ($spec['kind'] ?? 'text') : null);

        if (! $check['can_send']) {
            $why = collect($check['checks'])->firstWhere('level', SendPreflight::BLOCK);

            return ApiResponse::error('This message cannot be sent again now.', ['reason' => [(string) ($why['key'] ?? 'blocked')]], 422);
        }

        $row->forceFill([
            'status' => MessageStatus::Pending,
            'attempts' => 0,
            'failed_at' => null,
            'failure_code' => null,
            'failure_reason' => null,
            'context' => array_merge((array) $row->context, ['manual_retries' => $tries + 1]),
        ])->save();

        // The first attempt runs now, in the person's request, so what came of it is in the answer.
        $channel === 'email' ? SendEmailMessage::dispatchSync($row->id) : RetryWhatsappMessage::dispatchSync($row->id);

        $this->audit->log('lead_message.retried', $request->user(), $lead, ['message' => $row->uuid, 'channel' => $channel, 'attempt' => $tries + 1]);

        return ApiResponse::success(['message' => new LeadMessageResource($row->refresh()->load('user:id,uuid,name'))]);
    }

    /** Preview a template filled in for this lead, before anyone sends it. */
    public function preview(Request $request, string $uuid)
    {
        $lead = $this->lead($uuid);
        $this->authorize('view', $lead);

        $data = $request->validate([
            'template_uuid' => ['required_without:body', 'nullable', 'uuid'],
            // What is being written right now: filled in for this lead exactly as it would be sent.
            'body' => ['required_without:template_uuid', 'nullable', 'string', 'max:'.config('services.whatsapp.max_body_length')],
        ]);

        $source = filled($data['template_uuid'] ?? null)
            ? MessageTemplate::where('uuid', $data['template_uuid'])->active()->firstOrFail()->body
            : (string) $data['body'];

        return ApiResponse::success([
            'body' => $this->renderer->render($source, $lead, $request->user()),
            // The placeholders that had nothing to fill them: dropped from the message, and said so.
            'dropped' => $this->renderer->dropped($source, $lead, $request->user()),
        ]);
    }

    /**
     * Stop messaging this lead. Reversible by an admin, because a rep ticking
     * the wrong row should not cost the customer their contact permanently.
     */
    public function optOut(Request $request, string $uuid)
    {
        $lead = $this->lead($uuid);
        $this->authorize('update', $lead);

        $data = $request->validate(['opted_out' => ['required', 'boolean']]);

        if ($data['opted_out'] === false && ! $request->user()->isAdmin()) {
            return ApiResponse::error('Only an admin can re-enable WhatsApp for a lead.', null, 403);
        }

        $lead->forceFill([
            'whatsapp_opt_out_at' => $data['opted_out'] ? now() : null,
        ])->saveQuietly();

        if ($data['opted_out']) {
            LeadSignal::dispatch($lead, 'lead.consent_revoked', ['channel' => 'whatsapp'], $request->user());
        }

        $this->activities->log(
            $lead,
            ActivityType::WhatsappOptedOut,
            $request->user(),
            $data['opted_out'] ? 'أوقف استقبال رسائل واتساب' : 'أعاد تفعيل رسائل واتساب',
        );

        $this->audit->log('lead.whatsapp_opt_out', $request->user(), $lead, ['opted_out' => $data['opted_out']]);

        if ($data['opted_out']) {
            ConsentSignals::revoked($lead, 'whatsapp', $request->user());
        }

        return ApiResponse::success([
            'whatsapp_opt_out_at' => $lead->whatsapp_opt_out_at?->toIso8601String(),
        ]);
    }

    private function lead(string $uuid): Lead
    {
        return Lead::where('uuid', $uuid)->firstOrFail();
    }
}
