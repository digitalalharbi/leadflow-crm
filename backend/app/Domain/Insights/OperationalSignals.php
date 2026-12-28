<?php

namespace App\Domain\Insights;

use App\Domain\Leads\LeadCounters;
use App\Domain\Notifications\AlertLedger;
use App\Models\Campaign;
use App\Models\ClientRule;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\TenantSetting;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;

/**
 * The operational signals alerts are made of, in one place. M6 (notifications) calls {@see self::detect()} and decides
 * how and to whom to tell; nothing here sends, changes or proposes anything, and nothing here is sent to a model.
 *
 * Four signals, each judged on completed days (the window ends yesterday) against the workspace's own history and the
 * line its client set, never a fixed number:
 *
 *  - `budget_anomaly`: a campaign's spend moved off the pace of its plan (yesterday against its daily budget, or the
 *    share of its total budget spent against the share of its days gone), by more than the client's allowed change.
 *  - `source_silence`: a source that brought leads at a steady rhythm has brought none for much longer than that rhythm.
 *  - `reply_overdue`: customers still waiting for a first contact past the workspace's target, counted by the very rule
 *    the list uses, so the number is the length of the list it links to.
 *  - `quality_drop`: one campaign's qualified share fell against its own earlier weeks.
 *
 * Every signal says why (`reason`), what it saw (`evidence`, whole counts and percents; money only for budget_anomaly,
 * which is an in-product alert), how sure it is (`confidence`, from `sample`) and where the matching list is (`link`).
 * All reads run under the workspace's tenant scope.
 */
final class OperationalSignals
{
    /** @return list<array{kind:string,scope:string,severity:string,reason:string,evidence:array<string,float|int|string|null>,sample:int,confidence:string,link:?string,window:array{from:string,to:string}}> */
    public function detect(?CarbonImmutable $today = null): array
    {
        $today ??= WorkspaceDay::today();
        $yesterday = $today->subDay();
        $settings = TenantSetting::query()->first();
        $window = ['from' => $yesterday->subDays(6)->toDateString(), 'to' => $yesterday->toDateString()];

        return array_values(array_merge(
            $this->budget($today, $window),
            $this->silence($today, $window),
            $this->overdue($settings, $window),
            $this->quality($today, $settings, $window),
        ));
    }

    /** The name of the problem, not of the day: the same silent source or late list is one episode until it goes away. */
    public static function alertKey(array $signal): string
    {
        return 'opsig:'.$signal['kind'].':'.($signal['scope'] !== '' ? $signal['scope'] : '-');
    }

    /**
     * Which of the detected signals to tell people about now, through the same ledger every other alert uses: a new
     * problem tells, a lasting one stays quiet inside its cooldown (and says it louder once, if nobody acted), and a
     * problem that went away is closed so that its return is news again. Nothing here sends; the caller does.
     *
     * @param  list<array<string,mixed>>  $signals  what {@see detect()} returned
     * @return list<array<string,mixed>> the signals to tell, each with `told` = notify|escalate
     */
    public function tell(array $signals): array
    {
        $now = [];
        $out = [];

        foreach ($signals as $signal) {
            $key = self::alertKey($signal);
            $now[$key] = true;
            $verdict = AlertLedger::raise($key);

            if ($verdict !== AlertLedger::QUIET) {
                $out[] = $signal + ['told' => $verdict];
            }
        }

        foreach (AlertLedger::openKeys('opsig:') as $open) {
            if (! isset($now[$open])) {
                AlertLedger::recover($open);
            }
        }

        return $out;
    }

    public static function confidence(int $sample): string
    {
        return $sample >= 50 ? 'high' : ($sample >= 15 ? 'medium' : 'low');
    }

    /** @param  array<string,mixed>  $f */
    private function signal(array $f): array
    {
        return $f + ['confidence' => self::confidence((int) $f['sample'])];
    }

    /** @return list<array<string,mixed>> */
    private function budget(CarbonImmutable $today, array $window): array
    {
        $yesterday = $today->subDay();
        $out = [];
        $campaigns = Campaign::query()->whereNull('archived_at')->where('status', 'active')->whereNotNull('external_id')->where('origin', 'sync')->get();
        $snap = MetricSnapshot::query()->whereIn('campaign_id', $campaigns->pluck('id'))->where('date', '<=', $yesterday->toDateString())
            ->selectRaw('campaign_id, sum(spend_minor) as total, sum(spend_minor) filter (where date = ?) as y, count(distinct date) as days', [$yesterday->toDateString()])->groupBy('campaign_id')->get()->keyBy('campaign_id');

        foreach ($campaigns as $c) {
            $s = $snap[$c->id] ?? null;
            $line = max(1, (int) (ClientRule::for($c->project_id)->max_budget_change_pct ?: 20));

            if ($s === null || (int) $s->days < 3) {
                continue;
            }

            // Pace of the plan: the share of the total budget spent against the share of the days gone.
            if ($c->lifetime_budget_minor && $c->starts_at && $c->ends_at && $c->ends_at->gt($c->starts_at)) {
                $planned = min(1, max(0, $c->starts_at->diffInDays($yesterday, false) + 1) / max(1, $c->starts_at->diffInDays($c->ends_at) + 1)) * 100;
                $actual = (int) $s->total / $c->lifetime_budget_minor * 100;

                if ($planned >= 10 && abs($actual - $planned) > $line) {
                    $out[] = $this->signal(['kind' => 'budget_anomaly', 'scope' => $c->name, 'severity' => abs($actual - $planned) > $line * 2 ? 'critical' : 'warning',
                        'reason' => $actual > $planned ? 'spent_ahead_of_plan' : 'spent_behind_plan',
                        'evidence' => ['spent_share_pct' => round($actual, 1), 'planned_share_pct' => round($planned, 1), 'line_pct' => $line, 'campaign' => $c->uuid],
                        'sample' => (int) $s->days, 'link' => '/campaigns', 'window' => $window]);

                    continue;
                }
            }

            // Pace of the day: yesterday's completed spend against the daily budget.
            if ($c->daily_budget_minor && (int) $s->y > 0 && abs((int) $s->y - $c->daily_budget_minor) / $c->daily_budget_minor * 100 > $line) {
                $out[] = $this->signal(['kind' => 'budget_anomaly', 'scope' => $c->name, 'severity' => 'warning',
                    'reason' => (int) $s->y > $c->daily_budget_minor ? 'spent_over_daily_budget' : 'spent_under_daily_budget',
                    'evidence' => ['yesterday_share_of_daily_pct' => round((int) $s->y / $c->daily_budget_minor * 100, 1), 'line_pct' => $line, 'campaign' => $c->uuid],
                    'sample' => (int) $s->days, 'link' => '/campaigns', 'window' => $window]);
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function silence(CarbonImmutable $today, array $window): array
    {
        $out = [];
        $from = $today->subDays(30)->startOfDay();
        $rows = Lead::query()->reorder()->whereNotNull('leads.platform')->where('leads.created_at', '>=', $from)->whereNull('leads.history_imported_at')
            ->selectRaw('leads.platform as p, count(*) as n, max(leads.created_at) as last')->groupBy('p')->get();

        foreach ($rows as $r) {
            $n = (int) $r->n;
            $last = CarbonImmutable::parse($r->last)->setTimezone(WorkspaceDay::zone());
            $quiet = (int) $last->startOfDay()->diffInDays($today);
            $rhythm = 30 / max(1, $n); // days between leads, on average

            // Ten leads is a rhythm; fewer is a guess. Silence means far longer than the rhythm, and at least two days.
            if ($n >= 10 && $quiet >= max(2, (int) ceil($rhythm * 4))) {
                $out[] = $this->signal(['kind' => 'source_silence', 'scope' => (string) $r->p, 'severity' => $quiet >= $rhythm * 8 ? 'critical' : 'warning',
                    'reason' => 'no_leads_for_much_longer_than_its_rhythm',
                    'evidence' => ['days_quiet' => $quiet, 'leads_in_30_days' => $n, 'usual_days_between_leads' => round($rhythm, 1)],
                    'sample' => $n, 'link' => '/leads?platform='.$r->p, 'window' => $window]);
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function overdue(?TenantSetting $settings, array $window): array
    {
        $target = (int) ($settings?->first_contact_target_minutes ?: 30);
        $week = Lead::query()->reorder()->where('leads.created_at', '>=', now()->subDays(7))->count();
        $waiting = (int) LeadCounters::tally(Lead::query()->reorder(), ['awaiting_contact'], 'UTC', $target)['awaiting_contact'];

        // The workspace's own volume decides what is a lot: a tenth of a week's leads, and never fewer than three.
        if ($waiting < max(3, (int) ceil($week * 0.1))) {
            return [];
        }

        return [$this->signal(['kind' => 'reply_overdue', 'scope' => '', 'severity' => $waiting >= max(10, $week * 0.3) ? 'critical' : 'warning',
            'reason' => 'waiting_past_the_first_contact_target',
            'evidence' => ['waiting' => $waiting, 'target_minutes' => $target, 'leads_this_week' => $week],
            'sample' => $week, 'link' => '/leads?view=awaiting_contact', 'window' => $window])];
    }

    /** @return list<array<string,mixed>> */
    private function quality(CarbonImmutable $today, ?TenantSetting $settings, array $window): array
    {
        $line = AnomalySettings::for($settings)->value('qualified_rate_drop') ?? 30;
        $yesterday = $today->subDay();
        $qualified = "leads.status in ('qualified','appointment','negotiation','won')";
        $rows = Lead::query()->reorder()->whereNotNull('leads.campaign_ref_id')->where('leads.created_at', '>=', $yesterday->subDays(27)->startOfDay())->where('leads.created_at', '<=', $yesterday->endOfDay())
            ->selectRaw("leads.campaign_ref_id as c,
                count(*) filter (where leads.created_at >= ?) as recent, count(*) filter (where leads.created_at >= ? and {$qualified}) as recent_q,
                count(*) filter (where leads.created_at < ?) as base, count(*) filter (where leads.created_at < ? and {$qualified}) as base_q",
                [$yesterday->subDays(6)->startOfDay(), $yesterday->subDays(6)->startOfDay(), $yesterday->subDays(6)->startOfDay(), $yesterday->subDays(6)->startOfDay()])
            ->groupBy('c')->get();
        $campaigns = Campaign::query()->whereIn('id', $rows->pluck('c'))->get()->keyBy('id');
        $out = [];

        foreach ($rows as $r) {
            if ((int) $r->recent < 15 || (int) $r->base < 30) {
                continue;
            }

            $recent = (int) $r->recent_q / (int) $r->recent * 100;
            $base = (int) $r->base_q / (int) $r->base * 100;

            if ($base >= 10 && $recent <= $base * (1 - $line / 100) && isset($campaigns[$r->c])) {
                $c = $campaigns[$r->c];
                $out[] = $this->signal(['kind' => 'quality_drop', 'scope' => $c->name, 'severity' => $recent <= $base * 0.4 ? 'critical' : 'warning',
                    'reason' => 'qualified_share_fell_against_its_own_earlier_weeks',
                    'evidence' => ['recent_qualified_pct' => round($recent, 1), 'earlier_qualified_pct' => round($base, 1), 'line_pct' => $line, 'recent_leads' => (int) $r->recent, 'campaign' => $c->uuid],
                    'sample' => (int) $r->recent, 'link' => '/leads?campaign_ref='.$c->uuid, 'window' => $window]);
            }
        }

        return $out;
    }
}
