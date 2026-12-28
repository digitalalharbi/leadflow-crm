<?php

namespace App\Domain\Tracking;

use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\QualificationStatus;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Models\WhatsappInboundMessage;
use App\Services\Whatsapp\WhatsappManager;
use App\Support\WorkspaceDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The WhatsApp numbers, kept apart: a tap on a link, a visit, a message that really arrived, who sent it, whether it opened a
 * conversation, whether anything ties it to a link, and what became of it. None is derived from another, and a tap is never a message.
 *
 * Without a WhatsApp connection the message numbers are `null` ("unavailable"), never 0: nothing was measured, which is not the same
 * as nobody writing. With only simulated messages they are labelled `test`; with a live connection test rows are never mixed in.
 */
class WhatsappMetrics
{
    public function __construct(private WhatsappManager $whatsapp) {}

    /** 'connected' · 'test' · 'unavailable' */
    public function availability(): string
    {
        if ($this->whatsapp->isLive($this->whatsapp->integration())) {
            return 'connected';
        }

        return WhatsappInboundMessage::query()->where('is_test', true)->exists() ? 'test' : 'unavailable';
    }

    /**
     * @param  list<int>|null  $linkIds  limit to these links
     * @return array<string,mixed>
     */
    public function compute(Carbon $from, Carbon $to, ?int $projectId = null, ?array $linkIds = null): array
    {
        $availability = $this->availability();

        $taps = TrackingEvent::query()->where('event_type', EventType::WhatsappClick->value)->whereRaw("meta->>'via' = 'link'")->whereBetween('occurred_at', [$from, $to])
            ->when($linkIds !== null, fn ($q) => $q->whereIn('tracking_link_id', $linkIds))
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId));

        $out = [
            'availability' => $availability,
            'range' => ['from' => WorkspaceDay::date($from), 'to' => WorkspaceDay::date($to)],
            // Taps on a link that opens a chat. A tap is not a message.
            'link_clicks' => (clone $taps)->count(),
            'estimated_unique_visits' => (clone $taps)->distinct()->count('visitor_id'),
            'metrics' => array_fill_keys(['inbound_messages', 'unique_senders', 'new_conversations', 'accepted_leads', 'human_replies', 'qualified_leads', 'appointments'], null) + ['conversations' => null],
            'reason' => $availability === 'unavailable' ? 'not_connected' : null,
        ];

        if ($availability === 'unavailable') {
            return $out;
        }

        $rows = $this->rows($availability === 'test', $from, $to, $projectId, $linkIds);
        $conversations = (clone $rows)->where('opens_conversation', true);
        $status = (clone $conversations)->selectRaw('attribution_status as s, count(*) as n')->groupBy('attribution_status')->pluck('n', 's');

        $leadIds = (clone $rows)->whereNotNull('lead_id')->distinct()->pluck('lead_id');

        $out['metrics'] = [
            'inbound_messages' => (clone $rows)->count(),
            'unique_senders' => (clone $rows)->distinct()->count('sender_key'),
            'new_conversations' => (clone $conversations)->count(),
            // Of the conversations: tied to a link by evidence, said-to-be (explicit inference), or tied to nothing.
            'conversations' => ['verified' => (int) ($status['verified'] ?? 0), 'inferred' => (int) ($status['inferred'] ?? 0), 'unattributed' => (int) ($status['unattributed'] ?? 0)],
            'accepted_leads' => (clone $rows)->where('lead_created', true)->whereNotNull('lead_id')->distinct()->count('lead_id'),
            // A person answered, not an automatic reply: only a connected channel has real replies.
            'human_replies' => $availability === 'connected' && $leadIds->isNotEmpty()
                ? LeadMessage::query()->whereIn('lead_id', $leadIds)->where('channel', MessageChannel::Whatsapp)->where('direction', MessageDirection::Outbound)
                    ->whereNotNull('user_id')->whereIn('status', ['sent', 'delivered', 'read'])->whereBetween('created_at', [$from, $to])->count()
                : ($availability === 'connected' ? 0 : null),
            // What became of the people who wrote: qualified by the workspace's own rules, and booked. Simulated messages have no
            // person behind them, so in test mode these stay "unavailable" rather than a 0 that was never measured.
            'qualified_leads' => $availability === 'connected'
                ? ($leadIds->isEmpty() ? 0 : Lead::query()->whereIn('id', $leadIds)->where('qualification_status', QualificationStatus::Qualified->value)->count())
                : null,
            'appointments' => $availability === 'connected'
                ? ($leadIds->isEmpty() ? 0 : Appointment::query()->whereIn('lead_id', $leadIds)->whereBetween('created_at', [$from, $to])->count())
                : null,
        ];
        $out['by_basis'] = (clone $rows)->selectRaw('attribution_basis as b, count(*) as n')->groupBy('attribution_basis')->pluck('n', 'b')->map(fn ($n) => (int) $n)->all();

        return $out;
    }

    /** @param  list<int>|null  $linkIds */
    private function rows(bool $test, Carbon $from, Carbon $to, ?int $projectId, ?array $linkIds): Builder
    {
        return WhatsappInboundMessage::query()->where('is_test', $test)->whereBetween('received_at', [$from, $to])
            ->when($linkIds !== null, fn ($q) => $q->whereIn('tracking_link_id', $linkIds))
            ->when($projectId, fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('tracking_link_id', TrackingLink::query()->where('project_id', $projectId)->select('id'))
                ->orWhereIn('lead_id', Lead::query()->where('project_id', $projectId)->select('id'))));
    }
}
