<?php

namespace App\Domain\Automation;

use App\Domain\Messaging\FailureReasons;
use App\Jobs\RunScheduledAction;
use App\Models\AutomationActionLog;
use App\Models\Lead;
use App\Models\ScheduledAction;

/**
 * A step that failed for a reason time can fix is tried again; one that failed for any other reason is not.
 *
 * What time fixes: a provider that was down or answered an error, and a rate limit. What it does not: an
 * invalid number, a closed WhatsApp window, a template nobody approved, a customer who opted out — trying
 * those again only repeats the failure and, for a customer, the nuisance. Those stay failed, with the group
 * that says whose move it is.
 *
 * The wait grows (5 minutes, 30 minutes, 3 hours) and stops after {@see self::MAX_ATTEMPTS} tries in all. The
 * retry is a scheduled step like any other, so it passes the guardrails again at the moment it runs: quiet
 * hours, the daily cap, the duplicate window, a person having taken the lead over.
 */
class Retries
{
    /** Groups of {@see FailureReasons} that a later try can fix. */
    public const RETRYABLE = ['provider_error', 'rate_limited'];

    /** Minutes to wait before try 2, 3 and 4. */
    public const BACKOFF_MINUTES = [5, 30, 180];

    public const MAX_ATTEMPTS = 4;

    public static function groupOf(?string $why): string
    {
        return FailureReasons::classify(null, $why)['group'];
    }

    public static function isRetryable(string $group): bool
    {
        return in_array($group, self::RETRYABLE, true);
    }

    /** Minutes until the next try after `$attempts` tries, or null when there is none left. */
    public static function delayAfter(int $attempts): ?int
    {
        return $attempts >= self::MAX_ATTEMPTS ? null : (self::BACKOFF_MINUTES[$attempts - 1] ?? null);
    }

    /**
     * Put the failed step back on the clock when it deserves another try. Runs inside the lead's tenant context.
     *
     * @param  array<string,mixed>  $action
     * @return bool whether a retry was scheduled (the row then reads "waiting", not "failed")
     */
    public function schedule(Lead $lead, AutomationActionLog $row, array $action, string $why): bool
    {
        $group = self::groupOf($why);
        $attempts = max(1, (int) $row->attempts);
        $delay = self::delayAfter($attempts);

        $row->forceFill(['failure_group' => $group]);

        if (! self::isRetryable($group) || $delay === null || $lead->trashed() || $lead->status?->isClosed() || $lead->automation_state === Lead::AUTOMATION_HANDED_OFF) {
            $row->save();

            return false;
        }

        $runAt = now()->addMinutes($delay);
        $trail = (array) ($row->attempt_trail ?? []);
        $trail[] = ['attempt' => $attempts, 'at' => now()->toIso8601String(), 'group' => $group, 'why' => mb_substr($why, 0, 200)];

        $next = ScheduledAction::create([
            'lead_id' => $lead->id,
            'automation_rule_id' => $row->automation_rule_id,
            'rule_name' => (string) ($row->rule_name ?? 'قاعدة'),
            'action' => $action,
            'run_at' => $runAt,
            'status' => ScheduledAction::PENDING,
        ]);

        $row->forceFill([
            'result' => AutomationActionLog::WAITING,
            'scheduled_action_id' => $next->id,
            'attempts' => $attempts + 1,
            'next_retry_at' => $runAt,
            'attempt_trail' => $trail,
            'description' => 'تعذّر مؤقتًا — محاولة '.($attempts + 1).' من '.self::MAX_ATTEMPTS.' بعد '.$delay.' دقيقة.',
            'happened_at' => $runAt,
        ])->save();

        // A delayed job on the sync driver would run at once, which is not what waiting means; the sweep finds it later.
        if (config('queue.default') !== 'sync') {
            RunScheduledAction::dispatch($next->id)->delay($runAt);
        }

        return true;
    }
}
