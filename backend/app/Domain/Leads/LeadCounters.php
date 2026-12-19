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
 *   qualified          open and qualification_status = 'qualified' (a current state; the funnel's
 *                      "reached qualified" is a different, cohort measure and is named as such).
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

    /** Excludes imported history from a response-time measure. */
    public static function liveSql(string $table = 'leads'): string
    {
        return "{$table}.history_imported_at is null";
    }

    /**
     * Every named rule as one SQL fragment.
     *
     * Timestamps are stored as UTC wall-clock, so "now" is too; the database's own session zone is
     * not something to depend on. The cutoff is computed here from an integer, never from input.
     *
     * @return array<string,string>
     */
    public static function sql(string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES): array
    {
        $open = PipelineOverview::openSql();
        $now = "(now() at time zone 'UTC')";
        $today = now()->setTimezone($timezone)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $cutoff = now()->utc()->subMinutes(max(0, $targetMinutes))->format('Y-m-d H:i:s');

        $awaiting = "({$open} and leads.status = 'new' and leads.first_contact_at is null and leads.history_imported_at is null and leads.created_at <= '{$cutoff}')";
        $stalled = PipelineOverview::stalledSql();
        $overdue = "({$open} and leads.next_follow_up_at is not null and leads.next_follow_up_at < {$now})";

        return [
            // Automation handed it over and a person has not picked it up.
            'needs_human' => "({$open} and leads.automation_state = 'handed_off' and (leads.last_contact_at is null or leads.last_contact_at <= leads.handed_off_at))",
            // We wrote, they did not answer, and a day has passed.
            'no_reply' => "({$open} and leads.first_contact_at is not null and leads.first_response_at is null and coalesce(leads.last_contact_at, leads.first_contact_at) < {$now} - interval '1 day')",
            'high_value' => sprintf('(%s and %s >= %s)', $open, PipelineOverview::VALUE, Thresholds::sql('high_value_from', Thresholds::workspace('high_value_from'))),
            'new_today' => "(leads.created_at >= '{$today}')",
            'qualified' => "({$open} and leads.qualification_status = 'qualified')",
            'stalled' => $stalled,
            // Coming toward us: interested or better, and still open.
            'interested' => "({$open} and leads.interest_level in ('interested','hot','visit_ready','reservation_ready'))",
            'hot' => "({$open} and leads.temperature = 'hot')",
            'awaiting_contact' => $awaiting,
            'uncontacted' => "({$open} and leads.first_contact_at is null and leads.history_imported_at is null)",
            'overdue' => $overdue,
            'needs_follow_up' => "({$awaiting} or {$overdue})",
            'priority' => "({$open} and leads.is_priority)",
            'unassigned' => "({$open} and leads.assigned_to is null)",
            'replied' => "({$open} and leads.first_response_at is not null)",
            'wrong_fit' => "({$open} and leads.wrong_fit)",
            'attention' => "(({$open} and leads.is_priority) or {$awaiting} or {$overdue} or {$stalled} or ({$open} and leads.temperature = 'hot') or ({$open} and leads.wrong_fit))",
            'attention_all' => "(({$open} and leads.is_priority) or {$awaiting} or {$overdue} or {$stalled} or ({$open} and leads.temperature = 'hot') or ({$open} and leads.wrong_fit) or ({$open} and leads.assigned_to is null))",
            'open' => "({$open})",
        ];
    }

    public static function rule(string $key, string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES): string
    {
        return self::sql($timezone, $targetMinutes)[$key];
    }

    /**
     * Counts of the requested rules over a scoped query, in one pass.
     *
     * @param  Builder<Lead>  $leads  already scoped: tenant, visibility, filters
     * @param  list<string>  $keys
     * @return array<string,int> every key, plus 'total'
     */
    public static function tally(Builder $leads, array $keys, string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES): array
    {
        $rules = self::sql($timezone, $targetMinutes);
        $select = ['count(*) as total'];

        foreach ($keys as $key) {
            $select[] = "count(*) filter (where {$rules[$key]}) as {$key}";
        }

        $row = (clone $leads)->reorder()->selectRaw(implode(', ', $select))->first();

        return ['total' => (int) $row->total] + collect($keys)->mapWithKeys(fn (string $key) => [$key => (int) $row->{$key}])->all();
    }

    /** Restricts a query to a named rule: the list behind the number. */
    public static function apply(Builder $query, string $key, string $timezone = 'UTC', int $targetMinutes = self::DEFAULT_TARGET_MINUTES): Builder
    {
        $sql = self::sql($timezone, $targetMinutes);

        return isset($sql[$key]) ? $query->whereRaw($sql[$key]) : $query;
    }
}
