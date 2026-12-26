<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\ManagerCenter;
use App\Domain\Home\AttentionImpact;
use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\LeadIntelligence;
use App\Domain\Leads\NextBestAction;
use App\Domain\Leads\PipelineOverview;
use App\Domain\Sla\SlaMonitor;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Lead;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What needs a person, right now, in one request.
 *
 * The dashboard's figures describe a period; this describes the moment. It is
 * the difference between "39 leads this month" and "three of them are waiting
 * on a first reply and one of those is hot" — the second is what somebody
 * opens the product to find out, and it should not take scrolling to reach.
 *
 * Every row is a count of something a person can go and fix, with the place
 * to fix it. A zero is not shown: a screen that lists eight things that are
 * fine teaches people not to read it.
 */
class CommandCenterController extends Controller
{
    public function __construct(private NextBestAction $nextBest) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $user = $request->user();
        $target = LeadCounters::targetFor($user);

        $open = fn () => Lead::query()->visibleTo($user)->whereRaw(PipelineOverview::openSql());

        // The same named rules the Leads list filters apply: see LeadCounters.
        $tally = (object) LeadCounters::tally(
            Lead::query()->visibleTo($user),
            ['open', 'awaiting_contact', 'overdue', 'hot', 'priority', 'unassigned', 'stalled', 'wrong_fit', 'message_failed', 'attention', 'attention_all'],
            LeadCounters::timezoneFor($user),
            $target,
        );

        $awaitingOutcome = Appointment::query()
            ->when(! $user->seesAllLeads(), fn ($q) => $q->where('assigned_to', $user->id))
            ->awaitingOutcome()
            ->count();

        // Both are the last week: a failure from March is history, not a task.
        $since = now()->subDays(7);

        // Counted over the leads this person may see: a company-wide count says what is happening elsewhere.
        $mine = fn ($query) => $user->isProjectScoped()
            ? $query->whereIn('lead_id', Lead::query()->visibleTo($user)->select('leads.id'))
            : $query;

        $automationFailures = $mine(AutomationRun::query())
            ->where('outcome', 'failed')->where('created_at', '>=', $since)->count();

        // Recommendations still waiting for somebody to say yes or no (the last week, as above).
        $decisions = $mine(AutomationActionLog::query())
            ->where('result', AutomationActionLog::NEEDS_HUMAN)->where('mode', AutomationRule::MODE_RECOMMEND)
            ->whereNotNull('action')->whereNull('decided_at')->where('created_at', '>=', $since)->count();

        $attention = collect([
            ['key' => 'priority', 'severity' => 'critical', 'count' => $tally->priority, 'href' => '/leads?priority=1'],
            ['key' => 'sla_breached', 'severity' => 'critical', 'count' => $tally->awaiting_contact, 'href' => '/leads?view=awaiting_contact', 'minutes' => $target],
            ['key' => 'overdue_follow_ups', 'severity' => 'critical', 'count' => $tally->overdue, 'href' => '/leads?view=overdue'],
            ['key' => 'stalled', 'severity' => 'warning', 'count' => $tally->stalled, 'href' => '/leads?view=stalled'],
            ['key' => 'wrong_fit', 'severity' => 'warning', 'count' => $tally->wrong_fit, 'href' => '/leads?wrong_fit=1'],
            ['key' => 'hot', 'severity' => 'warning', 'count' => $tally->hot, 'href' => '/leads?view=hot'],
            ['key' => 'appointments_awaiting_outcome', 'severity' => 'warning', 'count' => $awaitingOutcome, 'href' => '/follow-ups'],
            ['key' => 'unassigned', 'severity' => 'warning', 'count' => $user->seesAllLeads() ? $tally->unassigned : 0, 'href' => '/leads?view=unassigned'],
            ['key' => 'automation_decisions', 'severity' => 'warning', 'count' => $user->seesAllLeads() ? $decisions : 0, 'href' => '/automation'],
            ['key' => 'automation_failures', 'severity' => 'warning', 'count' => $user->seesAllLeads() ? $automationFailures : 0, 'href' => '/automation'],
            ['key' => 'message_failures', 'severity' => 'warning', 'count' => $user->seesAllLeads() ? $tally->message_failed : 0, 'href' => '/leads?view=message_failed'],
        ])->filter(fn (array $row) => $row['count'] > 0)->values();

        // The day's movement per row, for people who see the whole workspace (a rep's slice has no workspace baseline).
        if ($user->seesAllLeads()) {
            $attention = app(AttentionImpact::class)->attach($attention);
        }

        return ApiResponse::success([
            'open_leads' => $tally->open,
            // Distinct leads behind the lead rows above: one lead on three rows is one lead.
            'attention_leads' => $user->seesAllLeads() ? $tally->attention_all : $tally->attention,
            'attention' => $attention,
            'recommended' => $this->recommended($open(), $target),
            'appointments_today' => $this->appointmentsToday($user),
            'workload' => $user->seesAllLeads() ? $this->workload($user) : [],
            'target_minutes' => $target,
            // The response promise, as numbers a manager can watch.
            'sla' => app(SlaMonitor::class)->summary($user, $target),
        ]);
    }

    /**
     * The manager's view: arrivals, qualified, overdue, stalled, response time,
     * appointment and conversion rates, revenue, the team ranked, the sources,
     * the funnel, the trend and the SLA ring. Managers and admins only.
     */
    public function manager(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $user = $request->user();
        abort_unless($user->seesAllLeads(), 403);

        $days = in_array((int) $request->input('days', 30), [7, 30, 90], true) ? (int) $request->input('days', 30) : 30;
        $target = LeadCounters::targetFor($user);

        return ApiResponse::success(app(ManagerCenter::class)->build($user, $days, $target));
    }

    /**
     * The five leads to work first, each with the reason in words.
     *
     * Ranked exactly as the work queue ranks them — the same candidates, the
     * same rules — because a dashboard that recommends one lead while "اعمل
     * الآن" opens another is two products disagreeing about the same customer.
     */
    /**
     * The few customers to start with, chosen from everything this person may see.
     *
     * Ranking in PHP needs candidates, and one SQL ordering cannot hold every kind of urgency: a workspace with
     * hundreds of customers waiting for a first call would fill the first forty with the best-scored of them and never
     * show the one who has waited longest, or the follow-up that is weeks overdue. So the pool is the union of the
     * best of each kind (priority and score, longest without a first contact, most overdue follow-up, longest
     * without an owner), and the decision is made over that pool, longest waiting first within the same urgency.
     */
    private function recommended($query, int $target): array
    {
        $pool = fn ($q) => $q->with(['project:id,uuid,name,automation_settings,scoring', 'assignee:id,uuid,name'])->limit(40)->get();

        $candidates = collect()
            // A priority lead is always inside the window the ranking sees.
            ->merge($pool((clone $query)->orderByDesc('is_priority')->orderByRaw('first_contact_at is not null')->orderBy('next_follow_up_at')->orderByDesc('score')))
            ->merge($pool((clone $query)->whereNull('first_contact_at')->orderBy('created_at')))
            ->merge($pool((clone $query)->whereNotNull('next_follow_up_at')->where('next_follow_up_at', '<', now())->orderBy('next_follow_up_at')))
            ->merge($pool((clone $query)->whereNull('assigned_to')->orderBy('created_at')))
            ->unique('id')
            ->values();

        return app(LeadIntelligence::class)->attach($candidates)
            ->map(fn (Lead $lead) => ['lead' => $lead, 'action' => $this->nextBest->for($lead, $target)])
            ->reject(fn (array $row) => in_array($row['action']['action'], ['wait', 'none'], true))
            // The same facts the work queue ranks on, so both screens agree; the longest wait goes first within an urgency.
            ->sort(fn (array $a, array $b) => [$this->nextBest->weight($a['action']), $a['lead']->created_at->getTimestamp()]
                <=> [$this->nextBest->weight($b['action']), $b['lead']->created_at->getTimestamp()])
            ->take(5)
            ->map(fn (array $row) => [
                'id' => $row['lead']->uuid,
                'name' => $row['lead']->full_name,
                'project' => $row['lead']->project?->name,
                'temperature' => $row['lead']->temperature?->value,
                'score' => $row['lead']->score,
                'action' => $row['action']['action'],
                'urgency' => $row['action']['urgency'],
                'reason' => $row['action']['reason'],
            ])
            ->values()
            ->all();
    }

    private function appointmentsToday(User $user): array
    {
        return Appointment::query()
            ->with('lead:id,uuid,full_name')
            ->whereBetween('scheduled_at', [WorkspaceDay::start(), WorkspaceDay::end()])
            ->whereIn('status', Appointment::BOOKED)
            ->when(! $user->seesAllLeads(), fn ($q) => $q->where('assigned_to', $user->id))
            ->orderBy('scheduled_at')
            ->limit(6)
            ->get()
            ->map(fn (Appointment $a) => [
                'id' => $a->uuid,
                'lead_id' => $a->lead?->uuid,
                'lead' => $a->lead?->full_name,
                'at' => $a->scheduled_at->toIso8601String(),
                'location' => $a->location,
            ])
            ->all();
    }

    /**
     * Who is carrying what. One grouped pass, then joined to names.
     *
     * Shown to people who can see every lead only: a rep looking at a league
     * table of colleagues' backlogs is a different product from one looking at
     * their own queue.
     */
    private function workload(User $user): array
    {
        $rows = Lead::query()
            ->whereRaw(PipelineOverview::openSql())
            ->whereNotNull('assigned_to')
            ->select('assigned_to', DB::raw('count(*) as open'),
                DB::raw('count(*) filter (where '.LeadCounters::rule('overdue').') as overdue'),
                DB::raw('count(*) filter (where '.LeadCounters::rule('hot').') as hot'))
            ->groupBy('assigned_to')
            ->get()
            ->keyBy('assigned_to');

        return User::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->whereIn('id', $rows->keys())
            ->orderBy('name')
            ->get(['id', 'uuid', 'name'])
            ->map(fn (User $u) => [
                'id' => $u->uuid,
                'name' => $u->name,
                'open' => (int) $rows[$u->id]->open,
                'overdue' => (int) $rows[$u->id]->overdue,
                'hot' => (int) $rows[$u->id]->hot,
            ])
            ->sortByDesc('open')
            ->values()
            ->all();
    }
}
