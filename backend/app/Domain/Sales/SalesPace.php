<?php

namespace App\Domain\Sales;

use App\Domain\Leads\LeadCounters;
use App\Models\SalesGoal;
use App\Models\SalesTeam;
use App\Models\User;
use App\Services\Leads\LeadQueryBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * What each person (and each team) did today or this week, next to what their monthly goal asks of that many days.
 *
 * Every figure is the length of the list its `href` opens: it is counted by the leads list's own query (`LeadQueryBuilder`,
 * visibility included) from the same parameters the link carries, so a number and its list cannot differ. Received, tried and
 * reached are counted over the leads that ARRIVED in the window (LeadCounters' contact rules); won is counted by the day it was
 * won, which is the clock the goals use. Both read the day in the workspace's timezone, in the list's own filter, so the link opens it. The expectation is the month's won goal spread evenly over the month's days; a person with
 * no goal has none, and no goal is never shown as a miss.
 */
final class SalesPace
{
    public function __construct(private LeadQueryBuilder $queries) {}

    /** @return array{window:string,from:string,to:string,days:int,rows:list<array<string,mixed>>} */
    public function build(User $viewer, string $window, ?CarbonImmutable $day = null): array
    {
        $tz = LeadCounters::timezoneFor($viewer);
        // `$day` pins the window to one finished day (a summary written the morning after), read in the same workspace clock.
        $today = $day !== null ? CarbonImmutable::parse($day->toDateString(), $tz)->startOfDay() : CarbonImmutable::now($tz)->startOfDay();
        $from = $window === 'week' ? $today->startOfWeek(CarbonImmutable::SUNDAY) : $today;
        $days = (int) $from->diffInDays($today) + 1;
        $month = $today->startOfMonth();

        $goals = SalesGoal::query()->where('period', $month->toDateString())->where('metric', 'won')->get();
        $rows = [];

        if ($viewer->seesAllLeads()) {
            foreach (SalesTeam::query()->with('members:id,uuid')->orderBy('name')->get() as $team) {
                $goal = $goals->first(fn (SalesGoal $g) => $g->sales_team_id === $team->id);
                $rows[] = $this->row('team', $team->uuid, $team->name, $team->members->pluck('uuid')->all(), $goal, $from, $today, $days, $month, $viewer);
            }
            $people = User::query()->inWorkspace()->where('is_active', true)->whereIn('id', fn ($q) => $q->select('assigned_to')->from('leads')->whereNotNull('assigned_to'))->orderBy('name')->get(['id', 'uuid', 'name']);
        } else {
            $people = collect([$viewer]);
        }

        foreach ($people as $p) {
            $goal = $goals->first(fn (SalesGoal $g) => $g->user_id === $p->id && $g->sales_team_id === null);
            $rows[] = $this->row('person', $p->uuid, $p->name, [$p->uuid], $goal, $from, $today, $days, $month, $viewer);
        }

        return ['window' => $window, 'from' => $from->toDateString(), 'to' => $today->toDateString(), 'days' => $days, 'rows' => $rows];
    }

    /**
     * @param  list<string>  $uuids  the people the row stands for
     * @return array<string,mixed>
     */
    private function row(string $kind, string $id, string $name, array $uuids, ?SalesGoal $goal, CarbonImmutable $from, CarbonImmutable $to, int $days, CarbonImmutable $month, User $viewer): array
    {
        $cell = function (array $extra) use ($uuids, $viewer): array {
            $params = ['assigned_to' => $uuids] + $extra;
            $count = $uuids === [] ? 0 : (int) $this->queries->build(Request::create('/leads', 'GET', $params), $viewer)->reorder()->count();

            return ['count' => $count, 'href' => $uuids === [] ? null : '/leads?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986)];
        };
        $window = ['day_from' => $from->toDateString(), 'day_to' => $to->toDateString()];
        $won = $cell(['status' => ['won'], 'won_from' => $from->toDateString(), 'won_to' => $to->toDateString()]);
        $expected = $goal === null ? null : round($goal->target / $month->daysInMonth * $days, 1);

        return [
            'kind' => $kind,
            'id' => $id,
            'name' => $name,
            'received' => $cell($window),
            'attempted' => $cell($window + ['contact' => 'attempted']),
            'reached' => $cell($window + ['contact' => 'reached']),
            'won' => $won,
            'expected_won' => $expected,
            'pace' => $expected === null ? null : ($won['count'] >= $expected ? 'ahead' : 'behind'),
        ];
    }

    /**
     * The same figures as a section of a written summary (DigestComposer's `lists` shape: a title, short lines, a link per line), so
     * the email and the board read one calculation. One line per person and team with something to say; a person with a goal gets
     * the verdict, a person without one gets none. Null when there is nobody to show.
     *
     * @return array{title:string,items:list<string>,links:list<?string>}|null
     */
    public function digestSection(User $viewer, ?CarbonImmutable $day = null): ?array
    {
        $rows = array_values(array_filter($this->build($viewer, 'day', $day)['rows'], fn (array $r) => $r['received']['count'] + $r['attempted']['count'] + $r['won']['count'] > 0));

        if ($rows === []) {
            return null;
        }

        return [
            'title' => 'وتيرة الفريق',
            'items' => array_map(fn (array $r) => sprintf('%s — وصل %d، حاولنا %d، كسب %d%s', $r['name'], $r['received']['count'], $r['attempted']['count'], $r['won']['count'], $r['pace'] === null ? '' : ($r['pace'] === 'behind' ? ' (متأخر عن الهدف)' : ' (قدّام الهدف)')), $rows),
            'links' => array_map(fn (array $r) => $r['received']['href'], $rows),
        ];
    }
}
