<?php

namespace App\Domain\Automation;

use App\Domain\Messaging\FailureReasons;
use App\Enums\ActivityType;
use App\Models\Appointment;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Services\Email\EmailManager;
use App\Support\WorkspaceDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the automation centre shows above the rules: eight numbers, each next
 * to the same number for the period before, and five pictures — how often it
 * works, how leads qualify, the follow-up rhythm, how much of the work was a
 * machine's and how much a person's, and the funnel that is the whole point:
 * a thousand leads in, the best few dozen in front of a person.
 */
class AutomationCentre
{
    /** Actions that speak to the customer. */
    private const CONTACT = ['send_whatsapp', 'send_email', 'share_file', 'ask_qualification', 'request_appointment', 'start_nurture'];

    /** Activities that are a person reaching the customer. */
    private const HUMAN = ['called', 'whatsapp_sent', 'email_sent', 'contacted', 'whatsapp_clicked', 'no_answer'];

    public function summary(int $days = 7): array
    {
        $now = now();
        $from = $now->copy()->subDays($days);
        $before = $from->copy()->subDays($days);

        $cards = [];

        foreach ([
            'all_actions' => fn ($a, $b) => $this->logs($a, $b)->whereIn('result', [AutomationActionLog::COMPLETED, AutomationActionLog::FAILED, AutomationActionLog::NEEDS_HUMAN])->count(),
            'auto_contacted' => fn ($a, $b) => $this->logs($a, $b)->where('result', AutomationActionLog::COMPLETED)->whereIn('action_type', self::CONTACT)->distinct()->count('lead_id'),
            'follow_ups' => fn ($a, $b) => $this->logs($a, $b)->where('result', AutomationActionLog::COMPLETED)
                ->where(fn ($q) => $q->whereNotNull('scheduled_action_id')->orWhereIn('action_type', ['schedule_follow_up', 'create_call_task'])->orWhere('trigger', 'lead.no_reply'))->count(),
            'qualified' => fn ($a, $b) => Lead::query()->whereBetween('qualified_at', [$a, $b])->count(),
            'appointments' => fn ($a, $b) => Appointment::query()->whereBetween('created_at', [$a, $b])->count(),
            'needs_human' => fn ($a, $b) => $this->logs($a, $b)->where('result', AutomationActionLog::NEEDS_HUMAN)->count(),
            'failed' => fn ($a, $b) => $this->logs($a, $b)->where('result', AutomationActionLog::FAILED)->count(),
        ] as $key => $count) {
            $value = $count($from, $now);
            $previous = $count($before, $from);
            $cards[$key] = ['value' => $value, 'previous' => $previous, 'change' => $value - $previous];
        }

        // Switched off, or on and not matched for a month.
        $inactive = AutomationRule::query()
            ->where(fn ($q) => $q->where('is_enabled', false)
                ->orWhereNull('last_matched_at')
                ->orWhere('last_matched_at', '<', $now->copy()->subDays(30)))
            ->count();
        $cards['inactive_rules'] = ['value' => $inactive, 'previous' => null, 'change' => null];

        $completed = $this->logs($from, $now)->where('result', AutomationActionLog::COMPLETED)->count();
        $failed = $cards['failed']['value'];
        $failures = $this->failures($from, $now);

        // A step that could not run because something is not set up (a mailbox login, an unconnected number, a project
        // with no files) says nothing about whether the automation works. The ring counts what was attempted and
        // either arrived or did not; set-up gaps are listed beside it with whose move each one is.
        $delivery = $failed - $failures['setup'] - $failures['consent'];

        return [
            'days' => $days,
            'cards' => $cards,
            'failures' => $failures,
            'success_rate' => $completed + $delivery > 0 ? (int) round($completed / ($completed + $delivery) * 100) : null,
            'success_rate_with_setup' => $completed + $failed > 0 ? (int) round($completed / ($completed + $failed) * 100) : null,
            'qualification' => $this->qualification($from, $now),
            'follow_up_trend' => $this->daily($days < 14 ? 14 : $days, fn ($a, $b) => $this->logs($a, $b)->where('result', AutomationActionLog::COMPLETED)
                ->where(fn ($q) => $q->whereNotNull('scheduled_action_id')->orWhereIn('action_type', ['schedule_follow_up', 'create_call_task'])->orWhere('trigger', 'lead.no_reply'))->count()),
            'human_vs_automated' => $this->humanVsAutomated($days < 14 ? 14 : $days),
            'funnel' => $this->funnel($from, $now),
            'workload' => $this->workload($from, $now),
        ];
    }

    /**
     * The period's failed steps by reason, each with whose move it is. Grouped in the database from the stored words,
     * so history written before the grouping existed is explained too.
     *
     * @return array{total:int, setup:int, consent:int, delivery:int, by_reason:list<array{group:string,kind:string,actor:string,count:int}>}
     */
    public function failures(Carbon $from, Carbon $to): array
    {
        $ownMail = app(EmailManager::class)->ownsSender();

        $rows = $this->logs($from, $to)->where('result', AutomationActionLog::FAILED)
            ->selectRaw(FailureReasons::sqlCase(['description']).' as reason, count(*) as total')
            ->groupBy('reason')->orderByDesc('total')->get();

        $by = $rows->map(fn ($row) => [
            'group' => $row->reason,
            'kind' => FailureReasons::kindOf($row->reason),
            'actor' => FailureReasons::actorOf($row->reason, $ownMail),
            'count' => (int) $row->total,
        ])->values();

        $of = fn (string $kind) => (int) $by->where('kind', $kind)->sum('count');

        return [
            'total' => (int) $by->sum('count'),
            'setup' => $of(FailureReasons::SETUP),
            'consent' => $of(FailureReasons::CONSENT),
            'delivery' => $of(FailureReasons::DELIVERY),
            'by_reason' => $by->all(),
        ];
    }

    /**
     * How much of the period's work was a machine's, and the time that saved. Both are estimates read from the
     * action log and the weights in `platform.manual_action_minutes`; with nothing carried out there is no figure
     * at all, never a zero that reads as a measurement.
     *
     * @return array{share:?int, automated:int, human:int, estimated_minutes:?int, estimated_actions:int, estimate:bool}
     */
    private function workload(Carbon $from, Carbon $to): array
    {
        $automated = $this->logs($from, $to)->where('result', AutomationActionLog::COMPLETED)->where('mode', AutomationRule::MODE_AUTO)->count();
        $human = LeadActivity::query()->whereBetween('created_at', [$from, $to])->whereNotNull('user_id')->whereIn('type', self::HUMAN)->count();
        $manual = app(AutomationInsights::class)->estimatedManual($from);
        $total = $automated + $human;

        return [
            'share' => $total > 0 ? (int) round($automated / $total * 100) : null,
            'automated' => $automated,
            'human' => $human,
            'estimated_minutes' => $manual['actions'] > 0 ? $manual['minutes'] : null,
            'estimated_actions' => $manual['actions'],
            'estimate' => true,
        ];
    }

    private function logs(Carbon $from, Carbon $to)
    {
        return AutomationActionLog::query()->whereBetween('happened_at', [$from, $to]);
    }

    private function qualification(Carbon $from, Carbon $to): array
    {
        return Lead::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('qualification_status as status, count(*) as total')
            ->groupBy('qualification_status')
            ->pluck('total', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    private function daily(int $days, callable $count): array
    {
        return collect(range($days - 1, 0))->map(function (int $ago) use ($count) {
            $start = now()->subDays($ago)->startOfDay();

            return ['date' => $start->toDateString(), 'value' => $count($start, $start->copy()->endOfDay())];
        })->all();
    }

    private function humanVsAutomated(int $days): array
    {
        $from = WorkspaceDay::daysAgo($days - 1);

        $automated = AutomationActionLog::query()
            ->where('happened_at', '>=', $from)
            ->where('result', AutomationActionLog::COMPLETED)
            ->selectRaw(WorkspaceDay::sqlDay('happened_at').' as day, count(*) as total')
            ->groupBy(DB::raw(WorkspaceDay::sqlDay('happened_at')))
            ->pluck('total', 'day');

        $human = LeadActivity::query()
            ->where('created_at', '>=', $from)
            ->whereNotNull('user_id')
            ->whereIn('type', self::HUMAN)
            ->selectRaw(WorkspaceDay::sqlDay('created_at').' as day, count(*) as total')
            ->groupBy(DB::raw(WorkspaceDay::sqlDay('created_at')))
            ->pluck('total', 'day');

        return collect(WorkspaceDay::lastDays($days))->map(function (string $day) use ($automated, $human) {
            return ['date' => $day, 'automated' => (int) ($automated[$day] ?? 0), 'human' => (int) ($human[$day] ?? 0)];
        })->all();
    }

    /**
     * The funnel the product is for: everything that arrived, what was real,
     * what automation reached, who engaged, who qualified, who became a
     * priority — and how few of them needed a person.
     */
    private function funnel(Carbon $from, Carbon $to): array
    {
        $leads = Lead::query()->whereBetween('created_at', [$from, $to]);

        $contacted = AutomationActionLog::query()
            ->where('result', AutomationActionLog::COMPLETED)
            ->whereIn('action_type', self::CONTACT)
            ->whereIn('lead_id', (clone $leads)->select('id'))
            ->distinct()
            ->count('lead_id');

        return [
            ['key' => 'received', 'count' => (clone $leads)->count()],
            ['key' => 'valid', 'count' => (clone $leads)->where('status', '!=', 'invalid')->where(fn ($q) => $q->whereNotNull('phone_normalized')->orWhereNotNull('email'))->count()],
            ['key' => 'auto_contacted', 'count' => $contacted],
            ['key' => 'engaged', 'count' => (clone $leads)->whereNotNull('first_response_at')->count()],
            ['key' => 'qualified', 'count' => (clone $leads)->where('qualification_status', 'qualified')->count()],
            ['key' => 'priority', 'count' => (clone $leads)->where('is_priority', true)->count()],
            ['key' => 'sales', 'count' => (clone $leads)->where('automation_state', Lead::AUTOMATION_HANDED_OFF)->whereNot('needs_human_reason', 'unreached')->count()],
        ];
    }

    /** The Action History, newest first, filtered the way a manager asks. */
    public function history(array $filters, int $perPage = 30, ?User $viewer = null)
    {
        return $this->historyQuery($filters, $viewer)->paginate(min(100, max(10, $perPage)));
    }

    /** The same rows as {@see history()} without paging, for the export: same filters, same visibility. */
    public function historyQuery(array $filters, ?User $viewer = null)
    {
        return AutomationActionLog::query()
            // What the system did about a lead is as private as the lead.
            ->when($viewer && (! $viewer->seesAllLeads() || $viewer->isProjectScoped()), fn ($q) => $q->whereHas('lead', fn ($l) => $l->visibleTo($viewer)))
            ->with(['lead:id,uuid,full_name,score', 'rule:id,uuid,name'])
            ->when($filters['result'] ?? null, fn ($q, $r) => $q->where('result', $r))
            ->when($filters['action'] ?? null, fn ($q, $a) => $q->where('action_type', $a))
            ->when($filters['reason'] ?? null, fn ($q, $g) => $q->where('result', AutomationActionLog::FAILED)->whereRaw('('.FailureReasons::sqlCase(['description']).') = ?', [$g]))
            ->when($filters['rule'] ?? null, fn ($q, $uuid) => $q->whereHas('rule', fn ($r) => $r->where('uuid', $uuid)))
            ->when($filters['lead'] ?? null, fn ($q, $uuid) => $q->whereHas('lead', fn ($l) => $l->where('uuid', $uuid)))
            // The last N days, and only the recommendations nobody has answered yet: what the home card counts, so the number is the list's length.
            ->when($filters['window'] ?? null, fn ($q, $days) => $q->where('created_at', '>=', now()->subDays((int) $days)))
            ->when($filters['pending'] ?? null, fn ($q) => $q->where('mode', AutomationRule::MODE_RECOMMEND)->whereNotNull('action')->whereNull('decided_at'))
            ->orderByDesc('happened_at')
            ->orderByDesc('id');
    }

    /** The human activities a summary compares against. */
    public static function humanTypes(): array
    {
        return array_values(array_filter(ActivityType::values(), fn ($t) => in_array($t, self::HUMAN, true)));
    }
}
