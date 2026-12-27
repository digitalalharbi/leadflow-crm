<?php

namespace App\Domain\Leads;

use App\Domain\Automation\Thresholds;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one place a lead count is defined.
 *
 * A number on a card and the rows behind the card must be the same predicate, and two cards that
 * use the same words must use the same predicate. Every endpoint that counts leads (the dashboard,
 * the operations home, the manager centre, the command centre, the work summary, the SLA monitor,
 * the lead segments) takes its SQL from here, and the Leads list filters take the same SQL, so a
 * count and the list it opens cannot drift apart.
 *
 * Every rule below is a lead-level predicate over an already scoped query (`visibleTo($user)`, the
 * workspace's tenant scope, and whatever date range, project or source filter the caller applied).
 * None of them reads another tenant: the tenant global scope is applied by the model, not here.
 *
 * THE RULES
 *
 *   open               status is not won, lost, invalid or no_response.
 *   hot                open and temperature = 'hot'.
 *   awaiting_contact   (first-contact overdue) open, status 'new', no first contact yet, not
 *                      imported history, and older than the workspace's first-contact target.
 *                      Leads automation is nurturing are included: automation messages are not a
 *                      person's contact, and the target is the workspace's promise to the lead.
 *   uncontacted        open, no first contact yet, not imported history, whatever its age.
 *   overdue            (overdue follow-up) open and next_follow_up_at is in the past.
 *   needs_follow_up    awaiting_contact or overdue: the leads a person owes a call to.
 *   needs_human        open, automation handed it off, and nobody has acted since the handoff.
 *   priority           open and is_priority.
 *   unassigned         open and nobody owns it.
 *   replied            open and the customer has answered.
 *   wrong_fit          open and flagged as a wrong fit.
 *   attention          the distinct leads behind the command centre's lead rows: priority,
 *                      awaiting_contact, overdue, stalled, hot, wrong_fit (and unassigned, for
 *                      people who see every lead). One lead on three rows is one lead here.
 *   reply_waiting      open, the customer wrote last and nobody has answered since (their message is newer
 *                      than our last contact, or we never contacted them).
 *   due_later_today    open and the next follow-up falls from now to the end of the workspace's day
 *                      (what is already past is `overdue`, so the two never share a lead).
 *   team_waiting       not won, lost, invalid or no-response, and classified priority, hot or qualified: the dashboard
 *                      journey's «ينتظر الفريق». Same meaning as before it was a rule; now it opens the list it counts.
 *   hot_unassigned     hot and nobody owns it: the leads to hand out first.
 *   no_reply_48h       we wrote, they did not answer, and two days have passed (no_reply is one day).
 *   due_today          open and the next follow-up falls on or before the end of the workspace's local today.
 *   mine_today         due_today or awaiting_contact, owned by the person looking. Needs the user's id;
 *                      without one the rule matches nothing, never everything.
 *   qualified          open and qualification_status = 'qualified' (a current state; the funnel's
 *                      "reached qualified" is a different, cohort measure and is named as such).
 *   not_qualified      open and qualification_status = 'not_qualified' (a person or a rule said no, with a reason).
 *   needs_review       open and qualification_status = 'needs_review' (the rules could not decide).
 *   unreachable        open and qualification_status = 'unreachable' (the whole contact sequence ran and nobody answered).
 *   unassessed         open and not judged yet: 'unqualified' or 'partially_qualified'.
 *   ready              open and the customer is visit-ready or reservation-ready: the customers to act on now.
 *
 * ATTRIBUTION COVERAGE (not a work queue: these answer "can we say where the lead came from")
 *   attribution_eligible    a lead that arrived by a channel that can carry evidence: not a manual entry, not imported
 *                           history, not merged into another. The denominator.
 *   attribution_evidenced   eligible, and its current attribution is verified or inferred (a documented touch exists).
 *   attribution_unattributed eligible and not evidenced: unattributed, or not yet evaluated.
 *   Coverage = evidenced / eligible, as `attributionCoverage()`. Only the lead rules above count as work; these never do.
 *
 * The contact-coverage rules are COHORT rules (they count a lead whatever its stage is now) and never include
 * imported history. They read the two clocks a person sets, never an automatic message:
 *
 *   attempted            a person tried to reach the lead at least once (reached or not).
 *   unattempted          nobody has tried: the leads behind "N without an attempt".
 *   reached              a person actually reached the lead (a conversation, or the customer answered).
 *   cohort_qualified     qualified by the rules or a person, or past that stage, whatever its stage is now.
 *   cohort_visit         reached the visit stage or beyond (appointment, negotiation, won).
 *   cohort_won           won.
 *   attempted_in_target  the first attempt came within the workspace's first-contact target of the lead arriving.
 *
 * Response-time measures (first contact speed, first response) never include imported history:
 * a lead imported from a spreadsheet was "created" today and contacted months ago.
 */
final class LeadCounters
{
    public const DEFAULT_TARGET_MINUTES = 30;

    /** The workspace's first-contact target, in minutes. */
    public static function targetFor(?User $user): int
    {
        return (int) ($user?->tenant?->settings?->first_contact_target_minutes ?? self::DEFAULT_TARGET_MINUTES);
    }

    /** The workspace's timezone, for "today". */
    public static function timezoneFor(?User $user): string
    {
        return (string) ($user?->tenant?->settings?->timezone ?: 'UTC');
    }

    /** A share of a whole, in percent to one decimal; null (shown as a dash) when there is no whole. */
    public static function rate(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /** Leads whose current owner received them on or after a date (Y-m-d). Live leads only: an import is not a hand-out. */
    public static function receivedSince(Builder $query, string $date): Builder
    {
        return $query->whereNotNull('leads.assigned_to')->whereNull('leads.history_imported_at')->whereDate('leads.assigned_at', '>=', $date);
    }

    /** Excludes imported history from a response-time measure. */
    public static function liveSql(string $table = 'leads'): string
    {
        return "{$table}.history_imported_at is null";
    }

    /** A customer's answer counts as an answer to our first message when it comes within this many days. */
    public const REPLY_WINDOW_DAYS = 7;

    /** Every rule, by name. */
    public const KEYS = [
        'needs_human', 'no_reply', 'high_value', 'new_today', 'qualified', 'stalled', 'interested',
        'hot', 'awaiting_contact', 'uncontacted', 'overdue', 'needs_follow_up', 'priority', 'unassigned',
        'replied', 'wrong_fit', 'attention', 'attention_all', 'open', 'reply_waiting', 'due_later_today',
        'hot_unassigned', 'no_reply_48h', 'due_today', 'mine_today', 'team_waiting', 'automated', 'queue',
        'not_qualified', 'needs_review', 'unassessed', 'unreachable', 'ready',
        'attribution_eligible', 'attribution_evidenced', 'attribution_unattributed',
        'attempted', 'unattempted', 'reached', 'attempted_in_target', 'cohort_qualified', 'cohort_visit', 'cohort_won',
        'cohort_contacted', 'cohort_replied', 'cohort_unanswered', 'message_failed', 'interest_late', 'rep_called', 'rep_whatsapped', 'rep_no_action',
    ];

    /**
     * Every named rule as one SQL fragment.
     *
     * @return array<string,string>
     */
    public static function sql(string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES, int $userId = 0): array
    {
        return collect(self::KEYS)->mapWithKeys(fn (string $key) => [$key => self::build($key, $timezone, $targetMinutes, $userId)])->all();
    }

    /**
     * One rule as SQL. Built on demand: two of the rules read the workspace's thresholds, and a screen
     * that needs only "hot" must not pay for them.
     *
     * Timestamps are stored as UTC wall-clock, so "now" is too; the database's own session zone is
     * not something to depend on. The cutoff is computed here from an integer, never from input.
     */
    public static function rule(string $key, string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES, int $userId = 0): string
    {
        return self::build($key, $timezone, $targetMinutes, $userId);
    }

    /** @see InterestSla::for() — the clock starts at the later of the level change and the customer's last message. */
    private static function interestLateSql(string $open, string $now): string
    {
        $window = collect(InterestSla::KEYS)
            ->map(fn (string $key, string $level) => sprintf("when '%s' then %s", $level, Thresholds::sql($key, Thresholds::workspace($key))))
            ->implode(' ');
        $since = 'coalesce(greatest(leads.interest_level_changed_at, leads.last_customer_message_at), leads.interest_at, leads.created_at)';
        $levels = "'".implode("','", array_keys(InterestSla::KEYS))."'";

        return "({$open} and leads.interest_level in ({$levels})"
            ." and not (leads.last_contact_at is not null and leads.last_contact_at >= {$since})"
            ." and ({$since} + (case leads.interest_level {$window} end) * interval '1 minute') <= {$now} - interval '1 minute')";
    }

    private static function build(string $key, string $timezone, int $targetMinutes, int $userId = 0): string
    {
        $open = PipelineOverview::openSql();
        // One instant for the whole fragment, read from the application clock (never the database's own): the "now"
        // and the end of the workspace's day must come from the same moment, or a lead due in the last seconds of the
        // day is on no list for the instant between the two reads, and a test that freezes time cannot reach the query.
        $at = now()->utc();
        // Microseconds kept: the database's own now() was exact, and a lead stamped a whole 48 hours ago must read as past, not as equal.
        $now = "('".$at->format('Y-m-d H:i:s.u')."'::timestamp)";

        return match ($key) {
            'open' => "({$open})",
            'hot' => "({$open} and leads.temperature = 'hot')",
            'awaiting_contact' => sprintf(
                "(%s and leads.status = 'new' and leads.first_contact_at is null and leads.history_imported_at is null and leads.created_at <= '%s')",
                $open,
                $at->copy()->subMinutes(max(0, $targetMinutes))->format('Y-m-d H:i:s'),
            ),
            'uncontacted' => "({$open} and leads.first_contact_at is null and leads.history_imported_at is null)",
            'overdue' => "({$open} and leads.next_follow_up_at is not null and leads.next_follow_up_at < {$now})",
            'needs_follow_up' => '('.self::build('awaiting_contact', $timezone, $targetMinutes).' or '.self::build('overdue', $timezone, $targetMinutes).')',
            // Automation handed it over and a person has not picked it up.
            'needs_human' => "({$open} and leads.automation_state = 'handed_off' and (leads.last_contact_at is null or leads.last_contact_at <= leads.handed_off_at))",
            // We wrote, they did not answer, and a day has passed.
            'no_reply' => "({$open} and leads.first_contact_at is not null and leads.first_response_at is null and coalesce(leads.last_contact_at, leads.first_contact_at) < {$now} - interval '1 day')",
            'high_value' => sprintf('(%s and %s >= %s)', $open, PipelineOverview::VALUE, Thresholds::sql('high_value_from', Thresholds::workspace('high_value_from'))),
            'new_today' => sprintf("(leads.created_at >= '%s')", now()->setTimezone($timezone)->startOfDay()->utc()->format('Y-m-d H:i:s')),
            'qualified' => "({$open} and leads.qualification_status = 'qualified')",
            // The qualification board: a person or a rule said no; the rules could not tell; nobody has judged.
            'not_qualified' => "({$open} and leads.qualification_status = 'not_qualified')",
            'needs_review' => "({$open} and leads.qualification_status = 'needs_review')",
            'unreachable' => "({$open} and leads.qualification_status = 'unreachable')",
            'unassessed' => "({$open} and leads.qualification_status in ('unqualified','partially_qualified'))",
            'ready' => "({$open} and leads.interest_level in ('visit_ready','reservation_ready'))",
            'stalled' => PipelineOverview::stalledSql(),
            // Coming toward us: interested or better, and still open.
            'interested' => "({$open} and leads.interest_level in ('interested','hot','visit_ready','reservation_ready'))",
            // A message to this person failed in the last week: a failure from March is history, not a task.
            // What the team did on a lead, from the activity log: a lead counts once per action type, however many times it was done.
            'rep_called' => "(exists (select 1 from lead_activities ra where ra.tenant_id = leads.tenant_id and ra.lead_id = leads.id and ra.type = 'called'))",
            'rep_whatsapped' => "(exists (select 1 from lead_activities ra where ra.tenant_id = leads.tenant_id and ra.lead_id = leads.id and ra.type = 'whatsapp_sent'))",
            'rep_no_action' => "(not exists (select 1 from lead_activities ra where ra.tenant_id = leads.tenant_id and ra.lead_id = leads.id and ra.type in ('called','whatsapp_sent')))",
            'message_failed' => sprintf("({$open} and exists (select 1 from lead_messages lm where lm.tenant_id = leads.tenant_id and lm.lead_id = leads.id and lm.status = 'failed' and lm.created_at >= '%s'))", now()->utc()->subDays(7)->format('Y-m-d H:i:s')),
            // An interested lead nobody has answered within its level's window: the same clock as InterestSla,
            // with the same per-project threshold (Thresholds::sql is the SQL form of Thresholds::forLead).
            'interest_late' => self::interestLateSql($open, $now),
            'priority' => "({$open} and leads.is_priority)",
            'unassigned' => "({$open} and leads.assigned_to is null)",
            // What the journey is nurturing on its own: the work nobody had to do.
            'automated' => "(leads.automation_state = '".Lead::AUTOMATION_NURTURING."')",
            // The rep's queue before ranking: open, and not left to the journey unless it turned hot, priority or qualified.
            // The Work screen's «بقي N» is this rule's count, so the number opens a list of the same length.
            'queue' => "({$open} and (leads.automation_state is null or leads.automation_state != '".Lead::AUTOMATION_NURTURING."' or leads.is_priority or leads.temperature = 'hot' or leads.qualification_status = 'qualified'))",
            'replied' => "({$open} and leads.first_response_at is not null)",
            'wrong_fit' => "({$open} and leads.wrong_fit)",
            'reply_waiting' => "({$open} and leads.last_customer_message_at is not null and (leads.last_contact_at is null or leads.last_contact_at < leads.last_customer_message_at))",
            'due_later_today' => sprintf(
                "({$open} and leads.next_follow_up_at is not null and leads.next_follow_up_at >= {$now} and leads.next_follow_up_at < '%s')",
                $at->copy()->setTimezone($timezone)->endOfDay()->utc()->format('Y-m-d H:i:s'),
            ),
            'team_waiting' => "(leads.status not in ('won','lost','invalid','no_response') and (".LeadClassification::sql('leads').") in ('priority','hot','qualified'))",
            'hot_unassigned' => "({$open} and leads.temperature = 'hot' and leads.assigned_to is null)",
            'no_reply_48h' => "({$open} and leads.first_contact_at is not null and leads.first_response_at is null and coalesce(leads.last_contact_at, leads.first_contact_at) < {$now} - interval '2 days')",
            'due_today' => sprintf(
                "({$open} and leads.next_follow_up_at is not null and leads.next_follow_up_at < '%s')",
                $at->copy()->setTimezone($timezone)->endOfDay()->utc()->format('Y-m-d H:i:s'),
            ),
            // The user id is an integer from the authenticated session, cast here: never text from a request.
            'mine_today' => $userId > 0
                ? sprintf('(leads.assigned_to = %d and (%s or %s))', $userId, self::build('due_today', $timezone, $targetMinutes), self::build('awaiting_contact', $timezone, $targetMinutes))
                : 'false',
            'attribution_eligible' => "(leads.history_imported_at is null and leads.merged_into_id is null and coalesce(leads.provider, '') <> 'manual')",
            'attribution_evidenced' => '('.self::build('attribution_eligible', $timezone, $targetMinutes).' and exists (select 1 from lead_attributions la where la.lead_id = leads.id and la.is_current and la.status in (\'verified\', \'inferred\')))',
            'attribution_unattributed' => '('.self::build('attribution_eligible', $timezone, $targetMinutes).' and not exists (select 1 from lead_attributions la where la.lead_id = leads.id and la.is_current and la.status in (\'verified\', \'inferred\')))',
            'cohort_qualified' => "(leads.qualification_status = 'qualified' or leads.status in ('qualified','appointment','negotiation','won'))",
            'cohort_visit' => "(leads.status in ('appointment','negotiation','won'))",
            'cohort_won' => "(leads.status = 'won')",
            // Communication quality, one definition: of the leads a person wrote to first, how many answered inside the window.
            'cohort_contacted' => '(leads.history_imported_at is null and leads.first_contact_at is not null)',
            'cohort_replied' => "(leads.history_imported_at is null and leads.first_contact_at is not null and leads.first_response_at is not null and leads.first_response_at >= leads.first_contact_at and leads.first_response_at <= leads.first_contact_at + interval '".self::REPLY_WINDOW_DAYS." days')",
            'cohort_unanswered' => '(leads.history_imported_at is null and leads.first_contact_at is not null and leads.first_response_at is null)',
            'attempted' => '(leads.history_imported_at is null and leads.first_attempt_at is not null)',
            'unattempted' => '(leads.history_imported_at is null and leads.first_attempt_at is null)',
            'reached' => '(leads.history_imported_at is null and leads.first_reached_at is not null)',
            'attempted_in_target' => sprintf(
                "(leads.history_imported_at is null and leads.first_attempt_at is not null and leads.first_attempt_at <= leads.created_at + interval '%d minutes')",
                max(0, $targetMinutes),
            ),
            'attention', 'attention_all' => '('.implode(' or ', array_filter([
                self::build('priority', $timezone, $targetMinutes),
                self::build('awaiting_contact', $timezone, $targetMinutes),
                self::build('overdue', $timezone, $targetMinutes),
                self::build('stalled', $timezone, $targetMinutes),
                self::build('hot', $timezone, $targetMinutes),
                self::build('wrong_fit', $timezone, $targetMinutes),
                $key === 'attention_all' ? self::build('unassigned', $timezone, $targetMinutes) : null,
            ])).')',
        };
    }

    /**
     * Counts of the requested rules over a scoped query, in one pass.
     *
     * @param  Builder<Lead>  $leads  already scoped: tenant, visibility, filters
     * @param  list<string>  $keys
     * @return array<string,int> every key, plus 'total'
     */
    public static function tally(Builder $leads, array $keys, string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES, int $userId = 0): array
    {
        $select = ['count(*) as total'];

        foreach ($keys as $key) {
            $select[] = 'count(*) filter (where '.self::build($key, $timezone, $targetMinutes, $userId).") as {$key}";
        }

        $row = (clone $leads)->reorder()->selectRaw(implode(', ', $select))->first();

        return ['total' => (int) $row->total] + collect($keys)->mapWithKeys(fn (string $key) => [$key => (int) $row->{$key}])->all();
    }

    /**
     * How much of the intake can say where it came from: evidence-qualified leads over accepted eligible leads.
     * A lead nobody has evaluated yet is not evidence-qualified, so the number can only go up when evidence is found.
     * `percent` is null (a dash) when there are no eligible leads, never zero.
     *
     * @param  Builder<Lead>  $leads  already scoped: tenant, visibility, period, project
     * @return array{eligible:int,evidenced:int,verified:int,inferred:int,unattributed:int,percent:?float}
     */
    public static function attributionCoverage(Builder $leads): array
    {
        $eligible = self::build('attribution_eligible', 'UTC', self::DEFAULT_TARGET_MINUTES);
        $status = fn (string $s) => "count(*) filter (where {$eligible} and exists (select 1 from lead_attributions la where la.lead_id = leads.id and la.is_current and la.status = '{$s}'))";

        $row = (clone $leads)->reorder()->selectRaw("count(*) filter (where {$eligible}) as eligible, {$status('verified')} as verified, {$status('inferred')} as inferred")->first();
        $eligibleN = (int) $row->eligible;
        $evidenced = (int) $row->verified + (int) $row->inferred;

        return [
            'eligible' => $eligibleN, 'evidenced' => $evidenced, 'verified' => (int) $row->verified, 'inferred' => (int) $row->inferred,
            'unattributed' => $eligibleN - $evidenced, 'percent' => self::rate($evidenced, $eligibleN),
        ];
    }

    /**
     * People and opportunities are different numbers: one person asking about two projects is one person and two opportunities,
     * and a person who filled in three forms for the same project is one opportunity. `people` counts linked contacts only;
     * leads not yet linked to a contact are reported as `unlinked` rather than guessed into the count.
     *
     * @param  Builder<Lead>  $leads  already scoped: tenant, visibility, period, project
     * @return array{opportunities:int,people:int,unlinked:int,multi_project_people:int}
     */
    public static function peopleCounts(Builder $leads): array
    {
        $row = (clone $leads)->reorder()->selectRaw('count(*) as opportunities, count(distinct leads.contact_id) as people, count(*) filter (where leads.contact_id is null) as unlinked')->first();

        $multi = (clone $leads)->reorder()->whereNotNull('leads.contact_id')->selectRaw('leads.contact_id')->groupBy('leads.contact_id')
            ->havingRaw('count(distinct coalesce(leads.project_id, 0)) > 1')->toBase();

        return [
            'opportunities' => (int) $row->opportunities,
            'people' => (int) $row->people,
            'unlinked' => (int) $row->unlinked,
            'multi_project_people' => (int) \DB::query()->fromSub($multi, 'm')->count(),
        ];
    }

    /** Restricts a query to a named rule: the list behind the number. */
    public static function apply(Builder $query, string $key, string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES, int $userId = 0): Builder
    {
        return in_array($key, self::KEYS, true) ? $query->whereRaw(self::build($key, $timezone, $targetMinutes, $userId)) : $query;
    }
}
