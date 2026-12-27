<?php

namespace App\Domain\Pipeline;

use App\Support\SqlClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How long leads stay in each open stage, from the stage changes people actually made.
 *
 * Source: the `status_changed` rows of `lead_activities` (`meta.to`). A stay starts at a change INTO the stage and ends
 * at the lead's next change; a stay with no next change is still running. Two numbers per stage, never blended:
 *
 *   left     the stays that ended: how many and their median days  (how long the stage takes when it works)
 *   waiting  the stays still running: how many and their median age (how long the ones stuck there have waited)
 *
 * A lead created straight into a stage has no change row, so it is not a stay here; a stage with no stays reports null,
 * a dash on the screen, never zero. The leads come from a query that already carries the caller's filters, visibility and
 * tenant scope, so a rep reads the stays of the leads they may see and no row of another workspace can reach this.
 * `waiting` counts only leads that are STILL in that stage, so it is a subset of the leads the board opens for it.
 */
final class StageDwell
{
    public function __construct(private Builder $leads) {}

    /** @return array{stages:list<array<string,mixed>>} */
    public function build(): array
    {
        $ids = (clone $this->leads)->reorder()->select('leads.id');

        $rows = DB::table('lead_activities as a')
            ->join('leads as l', 'l.id', '=', 'a.lead_id')
            ->whereIn('a.lead_id', $ids)
            ->where('a.type', 'status_changed')
            ->selectRaw("a.lead_id, a.meta->>'to' as stage, a.created_at as at,
                lead(a.created_at) over (partition by a.lead_id order by a.created_at, a.id) as left_at,
                l.status as current_status")
            ->toSql();

        $bindings = DB::table('lead_activities as a')
            ->join('leads as l', 'l.id', '=', 'a.lead_id')
            ->whereIn('a.lead_id', $ids)
            ->where('a.type', 'status_changed')
            ->getBindings();

        $now = SqlClock::nowUtc();
        $stats = DB::select("
            select stage,
              count(*) filter (where left_at is not null) as left_count,
              percentile_cont(0.5) within group (order by extract(epoch from (left_at - at)) / 86400) filter (where left_at is not null) as left_days,
              count(*) filter (where left_at is null and current_status = stage) as waiting_count,
              percentile_cont(0.5) within group (order by extract(epoch from ({$now} - at)) / 86400) filter (where left_at is null and current_status = stage) as waiting_days
            from ({$rows}) s
            group by stage", $bindings);

        $byStage = collect($stats)->keyBy('stage');
        $out = [];

        foreach (PipelineForecast::STAGES as $stage) {
            $r = $byStage->get($stage);
            $out[] = [
                'stage' => $stage,
                'left' => $r && (int) $r->left_count > 0 ? ['count' => (int) $r->left_count, 'median_days' => round((float) $r->left_days, 1)] : null,
                'waiting' => $r && (int) $r->waiting_count > 0 ? ['count' => (int) $r->waiting_count, 'median_days' => round((float) $r->waiting_days, 1)] : null,
            ];
        }

        return ['stages' => $out];
    }
}
