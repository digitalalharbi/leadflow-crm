<?php

namespace App\Domain\Intake;

use App\Domain\Leads\LeadCounters;
use App\Models\IntakeEvent;
use App\Models\Lead;
use Illuminate\Support\Carbon;

/**
 * What arrived in a period, said four honest ways: received (every delivery, retries included), unique (distinct events),
 * repeated (deliveries beyond the first) and what became of the unique ones. "Duplicate" here is the provider repeating itself;
 * a returning person is `re_engaged`, which is a different thing and is counted apart.
 */
final class IntakeSummary
{
    /**
     * @return array{days:int,received:int,unique:int,repeated:int,outcomes:array<string,int>,channels:list<array<string,mixed>>,unmapped:list<array<string,mixed>>,people:array<string,int>}
     */
    public function build(int $days = 7, ?int $projectId = null): array
    {
        $from = Carbon::now()->subDays($days);

        $rows = IntakeEvent::query()->where('received_at', '>=', $from)
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->selectRaw('channel, outcome, count(*) as uniq, coalesce(sum(seen_count),0) as received')
            ->groupBy('channel', 'outcome')->get();

        $outcomes = array_fill_keys([IntakeEvent::ACCEPTED, IntakeEvent::RE_ENGAGED, IntakeEvent::UNMAPPED, IntakeEvent::REJECTED, IntakeEvent::PENDING, IntakeEvent::FAILED], 0);
        $channels = [];

        foreach ($rows as $row) {
            $outcomes[$row->outcome] = ($outcomes[$row->outcome] ?? 0) + (int) $row->uniq;
            $c = &$channels[$row->channel];
            $c ??= ['channel' => $row->channel, 'received' => 0, 'unique' => 0, 'repeated' => 0, 'rejected' => 0, 'unmapped' => 0];
            $c['received'] += (int) $row->received;
            $c['unique'] += (int) $row->uniq;
            $c['repeated'] += (int) $row->received - (int) $row->uniq;
            $c['rejected'] += $row->outcome === IntakeEvent::REJECTED ? (int) $row->uniq : 0;
            $c['unmapped'] += $row->outcome === IntakeEvent::UNMAPPED ? (int) $row->uniq : 0;
            unset($c);
        }

        usort($channels, fn ($a, $b) => $b['received'] <=> $a['received']);

        $unmapped = IntakeEvent::query()->where('outcome', IntakeEvent::UNMAPPED)
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->orderByDesc('received_at')->limit(50)
            ->get(['uuid', 'channel', 'event_type', 'external_campaign_id', 'external_form_id', 'received_at', 'outcome_reason', 'seen_count'])
            ->map(fn (IntakeEvent $e) => [
                'id' => $e->uuid, 'channel' => $e->channel, 'event_type' => $e->event_type, 'campaign_id' => $e->external_campaign_id,
                'form_id' => $e->external_form_id, 'received_at' => $e->received_at?->toIso8601String(), 'reason' => $e->outcome_reason, 'seen' => $e->seen_count,
            ])->all();

        return [
            'days' => $days,
            'received' => array_sum(array_column($channels, 'received')),
            'unique' => array_sum(array_column($channels, 'unique')),
            'repeated' => array_sum(array_column($channels, 'repeated')),
            'outcomes' => $outcomes,
            'channels' => $channels,
            'unmapped' => $unmapped,
            // Forms and conversations are not people: the same person across projects is one contact and several opportunities.
            'people' => LeadCounters::peopleCounts(Lead::query()->where('leads.created_at', '>=', $from)->when($projectId, fn ($q) => $q->where('leads.project_id', $projectId))),
        ];
    }
}
