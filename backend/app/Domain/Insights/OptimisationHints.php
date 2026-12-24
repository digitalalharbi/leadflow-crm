<?php

namespace App\Domain\Insights;

use App\Domain\Analytics\LeadFunnel;
use App\Models\Lead;
use Carbon\CarbonInterface;

/**
 * Where the serious customer comes from, not just the cheapest one — as hints, never as actions.
 *
 * Three findings, each with the numbers and the size of the sample behind it, and silent when the sample is too small:
 *  - volume_vs_quality   the campaign that brings the most leads qualifies far fewer of them than another;
 *  - slow_first_contact  a campaign whose leads wait much longer for a first attempt than the workspace's norm;
 *  - untouched_leads     leads past their first day with no attempt at all (the coverage gap).
 *
 * Nothing here changes spend or pauses an ad. The qualified step is the funnel's own condition (`LeadFunnel::stages()`), so
 * a campaign cannot be "qualified" here and not on the campaigns table.
 */
final class OptimisationHints
{
    /** Fewer leads than this on a side and a rate is a coin toss. */
    public const MIN_LEADS = 10;

    /** @return list<array{key:string,kind:string,severity:string,values:array<string,mixed>,link:?string}> */
    public function build(CarbonInterface $from, CarbonInterface $to, ?int $projectId = null): array
    {
        $rows = $this->campaignRows($from, $to, $projectId);

        return array_values(array_filter([
            $this->volumeVsQuality($rows),
            $this->slowFirstContact($rows, $from, $to, $projectId),
            $this->untouched($from, $to, $projectId),
        ]));
    }

    /** One grouped query: every campaign's leads, qualified, contacted and median minutes to first attempt. @return list<object> */
    private function campaignRows(CarbonInterface $from, CarbonInterface $to, ?int $projectId): array
    {
        $qualified = LeadFunnel::stages()['qualified'];

        return Lead::query()->reorder()
            ->join('campaigns', fn ($j) => $j->on('campaigns.id', '=', 'leads.campaign_ref_id')->on('campaigns.tenant_id', '=', 'leads.tenant_id'))
            ->whereBetween('leads.created_at', [$from, $to])
            ->when($projectId, fn ($q) => $q->where('leads.project_id', $projectId))
            ->groupBy('campaigns.id', 'campaigns.uuid', 'campaigns.name')
            ->selectRaw("campaigns.uuid as uuid, campaigns.name as name, count(*) as leads,
                count(*) filter (where {$qualified}) as qualified,
                count(*) filter (where leads.first_contact_at is not null) as contacted,
                percentile_cont(0.5) within group (order by extract(epoch from (leads.first_contact_at - leads.created_at)) / 60)
                    filter (where leads.first_contact_at is not null and leads.first_contact_at >= leads.created_at) as median_minutes")
            ->get()->all();
    }

    /** @param list<object> $rows */
    private function volumeVsQuality(array $rows): ?array
    {
        $total = array_sum(array_map(fn ($r) => (int) $r->leads, $rows));
        $rate = fn ($r) => (int) $r->leads > 0 ? (int) $r->qualified / (int) $r->leads * 100 : 0;
        $eligible = array_values(array_filter($rows, fn ($r) => (int) $r->leads >= self::MIN_LEADS));

        if ($total === 0 || count($eligible) < 2) {
            return null;
        }

        usort($eligible, fn ($a, $b) => (int) $b->leads <=> (int) $a->leads);
        $big = $eligible[0];

        if ((int) $big->leads / $total * 100 < 25) {
            return null;
        }

        $better = collect($eligible)->filter(fn ($r) => $r->uuid !== $big->uuid && $rate($r) >= 5 && $rate($r) >= max($rate($big) * 2, $rate($big) + 5))
            ->sortByDesc(fn ($r) => $rate($r))->first();

        return $better === null ? null : $this->item('volume_vs_quality', 'recommendation', 'warning', [
            'a' => $big->name, 'b' => $better->name,
            'leads_a' => (int) $big->leads, 'leads_b' => (int) $better->leads,
            'rate_a' => round($rate($big), 1), 'rate_b' => round($rate($better), 1),
            'share_a' => (int) round((int) $big->leads / $total * 100),
        ], '/campaigns/'.$better->uuid);
    }

    /** @param list<object> $rows */
    private function slowFirstContact(array $rows, CarbonInterface $from, CarbonInterface $to, ?int $projectId): ?array
    {
        $overall = Lead::query()->reorder()->whereBetween('leads.created_at', [$from, $to])
            ->when($projectId, fn ($q) => $q->where('leads.project_id', $projectId))
            ->whereNotNull('leads.first_contact_at')->whereColumn('leads.first_contact_at', '>=', 'leads.created_at')
            ->selectRaw('percentile_cont(0.5) within group (order by extract(epoch from (leads.first_contact_at - leads.created_at)) / 60) as m, count(*) as n')
            ->first();

        if ($overall === null || $overall->m === null || (int) $overall->n < self::MIN_LEADS) {
            return null;
        }

        $norm = max(1.0, (float) $overall->m);
        $slow = collect($rows)->filter(fn ($r) => (int) $r->contacted >= self::MIN_LEADS && $r->median_minutes !== null
            && (float) $r->median_minutes >= 120 && (float) $r->median_minutes >= $norm * 2)
            ->sortByDesc(fn ($r) => (float) $r->median_minutes)->first();

        return $slow === null ? null : $this->item('slow_first_contact', 'insight', 'warning', [
            'name' => $slow->name, 'minutes' => (int) round((float) $slow->median_minutes), 'norm' => (int) round($norm),
            'contacted' => (int) $slow->contacted, 'leads' => (int) $slow->leads,
        ], '/campaigns/'.$slow->uuid);
    }

    /** Leads old enough to have been tried, with no attempt: the share of the period nobody phoned. */
    private function untouched(CarbonInterface $from, CarbonInterface $to, ?int $projectId): ?array
    {
        $row = Lead::query()->reorder()->whereBetween('leads.created_at', [$from, $to])
            ->where('leads.created_at', '<', now()->subDay())
            ->whereNotIn('leads.status', ['invalid', 'lost'])
            ->when($projectId, fn ($q) => $q->where('leads.project_id', $projectId))
            ->selectRaw('count(*) as total, count(*) filter (where leads.first_contact_at is null and leads.first_response_at is null and leads.status = \'new\') as untouched')
            ->first();

        $total = (int) ($row->total ?? 0);
        $untouched = (int) ($row->untouched ?? 0);

        if ($total < self::MIN_LEADS || $untouched === 0 || $untouched / $total < 0.3) {
            return null;
        }

        return $this->item('untouched_leads', 'insight', $untouched / $total >= 0.6 ? 'critical' : 'warning', [
            'count' => $untouched, 'total' => $total, 'percent' => (int) round($untouched / $total * 100),
        ], '/work');
    }

    /** @return array{key:string,kind:string,severity:string,values:array<string,mixed>,link:?string} */
    private function item(string $key, string $kind, string $severity, array $values, ?string $link): array
    {
        return compact('key', 'kind', 'severity', 'values', 'link');
    }
}
