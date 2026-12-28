<?php

namespace App\Domain\Tracking\Forms;

use App\Models\LandingForm;
use App\Support\WorkspaceDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How landing pages perform, counted in SESSIONS and said how many.
 *
 * One fixed definition, used everywhere on this screen and written into the answer so nobody has to guess:
 *   session            a visitor's stretch of activity ended by half an hour of silence (the tracking hub's own `visitor_sessions` id)
 *   eligible session   a session that was shown the page (a `visit` event on it)
 *   started            an eligible session that touched the form (`form_start`)
 *   start rate         started ÷ eligible
 *   completion rate    sessions that started AND were accepted by the server ÷ sessions that started
 *   accepted           the SERVER kept the submission (`lead_accepted`; `form_submit` before that existed) — never a browser's say-so
 *   unique leads       distinct people the accepted sessions became: a customer who filled twice is one
 * Qualified, visited and won are the state NOW of the leads accepted in the period (a cohort), read from the pipeline, not re-derived.
 *
 * Absent is never zero: a rate whose base is 0 is null. A group says how many sessions stand behind it, and a small one says so.
 * Nothing here ranks a winner or claims significance: the numbers are shown with their sample and the reader decides.
 * Private answers never appear — a field is named by its key and counted, never read.
 */
class LandingJourneyReport
{
    /** Below this many eligible sessions a rate is shown, but flagged: it moves too much to lean on. */
    public const MIN_SAMPLE = 30;

    private const SESSION_CAP = 50000;

    /** dimension → the SQL of the session subquery that yields it */
    private const DIMENSIONS = [
        'campaign' => 'campaign', 'source' => 'source', 'device' => 'device', 'version' => 'version_id', 'page' => 'form_id', 'day' => 'day',
    ];

    /**
     * @param  Collection<int,LandingForm>  $forms  the pages this answer is about (already restricted to what the reader may see)
     * @return array<string,mixed>
     */
    public function build(Collection $forms, Carbon $from, Carbon $to, string $by = 'campaign', bool $withFields = false): array
    {
        $by = array_key_exists($by, self::DIMENSIONS) ? $by : 'campaign';
        $linkIds = $this->linkIds($forms);

        if ($linkIds === []) {
            return $this->shape($by, [], $this->emptyTotals(), [], $from, $to, 0);
        }

        $tenantId = (int) $forms->first()->tenant_id;
        $rows = $this->sessions($tenantId, $linkIds, $from, $to)->get();
        $cohort = $this->cohort($tenantId, $linkIds, $from, $to);

        $groups = [];
        foreach ($rows as $s) {
            $key = $this->keyOf($by, $s);
            $groups[$key]['n'][] = $s;
        }

        // The people each group brought, and what became of them.
        $people = [];
        foreach ($cohort as $c) {
            $people[$this->keyOf($by, $c)][] = $c;
        }

        $labels = $this->labels($by, $forms);
        $out = [];
        foreach (array_unique([...array_keys($groups), ...array_keys($people)]) as $key) {
            $out[] = ['key' => (string) $key, 'label' => $labels[$key] ?? ($key === '' ? null : (string) $key)] + $this->counts(collect($groups[$key]['n'] ?? []), collect($people[$key] ?? []));
        }

        usort($out, fn ($a, $b) => $by === 'day' ? strcmp($a['key'], $b['key']) : ($b['eligible_sessions'] <=> $a['eligible_sessions']));

        return $this->shape(
            $by,
            $out,
            $this->counts($rows, collect($cohort)),
            $withFields ? $this->fields($tenantId, $linkIds, $from, $to, $forms->first(), $rows) : [],
            $from,
            $to,
            $rows->count(),
        );
    }

    /** @param  list<int>  $linkIds */
    private function sessions(int $tenantId, array $linkIds, Carbon $from, Carbon $to)
    {
        return DB::table('tracking_events as e')
            ->where('e.tenant_id', $tenantId)
            ->leftJoin('tracking_links as l', 'l.id', '=', 'e.tracking_link_id')
            ->whereIn('e.tracking_link_id', $linkIds)
            ->whereBetween('e.occurred_at', [$from, $to])
            ->whereNotNull('e.session_id')
            ->groupBy('e.session_id')
            ->orderByRaw('min(e.occurred_at) desc')
            ->limit(self::SESSION_CAP)
            ->selectRaw("e.session_id,
                coalesce(max(e.device), 'unknown') as device,
                coalesce(max(coalesce(e.utm_campaign, l.utm_campaign)), '') as campaign,
                coalesce(max(coalesce(e.utm_source, l.utm_source, e.platform)), '') as source,
                coalesce(max(e.form_version_id)::text, '') as version_id,
                coalesce(max(l.landing_form_id)::text, '') as form_id,
                to_char(min(e.occurred_at), 'YYYY-MM-DD') as day,
                bool_or(e.event_type = 'visit') as viewed,
                bool_or(e.event_type = 'form_start') as started,
                bool_or(e.event_type = 'form_submit_attempt') as attempted,
                bool_or(e.event_type = 'form_validated') as validated,
                bool_or(e.event_type in ('lead_accepted', 'form_submit')) as accepted,
                bool_or(e.event_type = 'form_rejected') as rejected,
                bool_or(e.event_type = 'form_duplicate') as duplicated");
    }

    /**
     * The people the period's accepted sessions became: one row per lead (a person who filled twice is one), with where they came
     * from and how far they got — read from the lead, not re-derived.
     *
     * @param  list<int>  $linkIds
     * @return list<object>
     */
    private function cohort(int $tenantId, array $linkIds, Carbon $from, Carbon $to): array
    {
        $first = DB::table('tracking_events as e')
            ->where('e.tenant_id', $tenantId)
            ->leftJoin('tracking_links as l', 'l.id', '=', 'e.tracking_link_id')
            ->join('leads as ld', 'ld.id', '=', 'e.lead_id')
            ->whereIn('e.tracking_link_id', $linkIds)
            ->whereBetween('e.occurred_at', [$from, $to])
            ->where('e.event_type', 'lead_accepted')
            ->whereNull('ld.deleted_at')
            ->groupBy('e.lead_id', 'ld.qualified_at', 'ld.won_at', 'ld.deal_value_minor')
            ->limit(self::SESSION_CAP)
            ->selectRaw("e.lead_id,
                coalesce(max(e.device), 'unknown') as device,
                coalesce(max(coalesce(e.utm_campaign, l.utm_campaign)), '') as campaign,
                coalesce(max(coalesce(e.utm_source, l.utm_source, e.platform)), '') as source,
                coalesce(max(e.form_version_id)::text, '') as version_id,
                coalesce(max(l.landing_form_id)::text, '') as form_id,
                to_char(min(e.occurred_at), 'YYYY-MM-DD') as day,
                (ld.qualified_at is not null) as qualified, (ld.won_at is not null) as won, coalesce(ld.deal_value_minor, 0) as deal_value")
            ->get();

        $visited = $first->isEmpty() ? collect() : DB::table('appointments')->whereIn('lead_id', $first->pluck('lead_id'))->whereNull('deleted_at')->whereNotNull('completed_at')->distinct()->pluck('lead_id')->flip();

        return $first->map(function ($r) use ($visited) {
            $r->visited = isset($visited[$r->lead_id]);

            return $r;
        })->all();
    }

    /**
     * Where the sessions that started the form stopped, by field: errors a field raised and the last field somebody was in when they left.
     * Keys and counts only — what anybody typed is never read.
     *
     * @param  list<int>  $linkIds
     * @return list<array<string,mixed>>
     */
    private function fields(int $tenantId, array $linkIds, Carbon $from, Carbon $to, ?LandingForm $form, Collection $sessions): array
    {
        $in = implode(',', array_map('intval', $linkIds));
        $started = max(1, $sessions->where('started', true)->count());

        $errors = DB::table('tracking_events as e')->where('e.tenant_id', $tenantId)
            ->whereRaw("e.tracking_link_id in ({$in})")->where('e.event_type', 'form_rejected')->whereBetween('e.occurred_at', [$from, $to])
            ->crossJoin(DB::raw("lateral json_array_elements_text(case when json_typeof(e.meta::json->'fields') = 'array' then e.meta::json->'fields' else '[]'::json end) as f(field)"))
            ->groupBy('f.field')->selectRaw('f.field as field, count(distinct e.session_id) as n')->pluck('n', 'field');

        $left = DB::table('tracking_events as e')->where('e.tenant_id', $tenantId)
            ->whereRaw("e.tracking_link_id in ({$in})")->where('e.event_type', 'form_abandon')->whereBetween('e.occurred_at', [$from, $to])->whereRaw("e.meta::json->>'field' is not null")
            ->groupByRaw("e.meta::json->>'field'")->selectRaw("e.meta::json->>'field' as field, count(distinct e.session_id) as n")->pluck('n', 'field');

        $snapshot = $form !== null ? ($form->published_version_id ? $form->publishedVersion?->snapshot : null) ?? FormDefinition::snapshot($form) : null;
        $names = collect($snapshot['fields'] ?? [])->mapWithKeys(fn ($f) => [(string) ($f['key'] ?? '') => (string) ($f['label'] ?? '')]);

        return collect([...$errors->keys(), ...$left->keys()])->unique()->map(fn ($key) => [
            'field' => (string) $key,
            'label' => $names[$key] ?? null,
            'error_sessions' => (int) ($errors[$key] ?? 0),
            'left_here_sessions' => (int) ($left[$key] ?? 0),
            'share_of_started' => round((((int) ($errors[$key] ?? 0)) + ((int) ($left[$key] ?? 0))) / $started * 100, 1),
        ])->sortByDesc(fn ($r) => $r['error_sessions'] + $r['left_here_sessions'])->values()->take(12)->all();
    }

    /**
     * @param  Collection<int,object>  $sessions
     * @param  Collection<int,object>  $people
     * @return array<string,mixed>
     */
    private function counts(Collection $sessions, Collection $people): array
    {
        $eligible = $sessions->where('viewed', true)->count();
        $started = $sessions->where('viewed', true)->where('started', true)->count();
        $startedAll = $sessions->where('started', true)->count();
        $completed = $sessions->where('started', true)->where('accepted', true)->count();
        $accepted = $sessions->where('accepted', true)->count();
        $rate = fn (int $n, int $base): ?float => $base > 0 ? round($n / $base * 100, 1) : null;

        return [
            'eligible_sessions' => $eligible,
            'started_sessions' => $started,
            'attempted_sessions' => $sessions->where('attempted', true)->count(),
            'validated_sessions' => $sessions->where('validated', true)->count(),
            'accepted_sessions' => $accepted,
            'rejected_sessions' => $sessions->where('rejected', true)->where('accepted', false)->count(),
            'duplicate_sessions' => $sessions->where('duplicated', true)->count(),
            'start_rate' => $rate($started, $eligible),
            'completion_rate' => $rate($completed, $startedAll),
            'conversion_rate' => $rate($sessions->where('viewed', true)->where('accepted', true)->count(), $eligible),
            'unique_leads' => $people->count(),
            'qualified' => $people->where('qualified', true)->count(),
            'visits' => $people->where('visited', true)->count(),
            'won' => $people->where('won', true)->count(),
            'revenue_minor' => (int) $people->where('won', true)->sum('deal_value'),
            // Said with every group: how many sessions stand behind it, and whether that is few.
            'sample_size' => $eligible,
            'low_sample' => $eligible < self::MIN_SAMPLE,
        ];
    }

    /** @return array<string,mixed> */
    private function emptyTotals(): array
    {
        return $this->counts(collect(), collect());
    }

    private function keyOf(string $by, object $row): string
    {
        return (string) ($row->{self::DIMENSIONS[$by]} ?? '');
    }

    /** @return array<string,?string> */
    private function labels(string $by, Collection $forms): array
    {
        return match ($by) {
            'page' => $forms->mapWithKeys(fn (LandingForm $f) => [(string) $f->id => $f->name])->all(),
            'version' => DB::table('landing_form_versions')->whereIn('landing_form_id', $forms->pluck('id'))->get(['id', 'version', 'variant'])
                ->mapWithKeys(fn ($v) => [(string) $v->id => 'v'.$v->version.($v->variant ? " · {$v->variant}" : '')])->all(),
            default => [],
        };
    }

    /** @return list<int> */
    private function linkIds(Collection $forms): array
    {
        if ($forms->isEmpty()) {
            return [];
        }

        return DB::table('tracking_links')->whereIn('landing_form_id', $forms->pluck('id'))->where('tenant_id', $forms->first()->tenant_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<array<string,mixed>>  $groups
     * @param  array<string,mixed>  $totals
     * @param  list<array<string,mixed>>  $fields
     * @return array<string,mixed>
     */
    private function shape(string $by, array $groups, array $totals, array $fields, Carbon $from, Carbon $to, int $sessions): array
    {
        return [
            'range' => ['from' => WorkspaceDay::date($from), 'to' => WorkspaceDay::date($to)],
            'by' => $by,
            'totals' => $totals,
            'groups' => $groups,
            'fields' => $fields,
            'truncated' => $sessions >= self::SESSION_CAP,
            'min_sample' => self::MIN_SAMPLE,
            'definitions' => ['session', 'eligible', 'start_rate', 'completion_rate', 'accepted', 'unique_leads', 'cohort', 'sample'],
        ];
    }
}
