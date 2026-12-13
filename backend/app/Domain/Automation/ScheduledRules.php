<?php

namespace App\Domain\Automation;

use App\Enums\LeadStatus;
use App\Events\LeadSignal;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Lead;
use Carbon\CarbonImmutable;
use Cron\CronExpression;

/**
 * The agents a workspace writes itself: at the hour it names, look over the open leads, and do the rule's actions for the
 * ones its conditions pick. Same conditions, actions, modes, guardrails and history as every other rule.
 *
 * A lead is not acted on again by the same agent until `repeat_after_days` has passed, and one turn takes at most
 * PER_RUN leads; the rest are still unhandled at the next turn.
 */
class ScheduledRules
{
    public const FREQUENCIES = ['hourly', 'daily', 'weekly'];

    public const PER_RUN = 100;

    public function __construct(private AutomationEngine $engine, private ConditionEvaluator $conditions) {}

    /** Runs this workspace's due agents; returns how many leads were acted on. */
    public function run(string $timezone): int
    {
        $now = CarbonImmutable::now($timezone);
        $acted = 0;

        $rules = AutomationRule::query()->forTrigger(AutomationRule::TRIGGER_SCHEDULE)->get();

        foreach ($rules as $rule) {
            if (! $this->due($rule, $now)) {
                continue;
            }

            // Claimed before the work, so a second runner or a crash half way does not start the same turn again.
            $rule->forceFill(['schedule_ran_at' => now()])->saveQuietly();
            $acted += $this->turn($rule);
        }

        return $acted;
    }

    /** Due if its last scheduled moment is after its last turn, so a missed tick runs once, not never. */
    private function due(AutomationRule $rule, CarbonImmutable $now): bool
    {
        $schedule = (array) $rule->schedule;
        $hour = (int) ($schedule['hour'] ?? 9);
        $cron = match ($schedule['frequency'] ?? 'daily') {
            'hourly' => '0 * * * *',
            'weekly' => "0 {$hour} * * ".(int) ($schedule['weekday'] ?? 0),
            default => "0 {$hour} * * *",
        };

        $previous = CarbonImmutable::instance((new CronExpression($cron))->getPreviousRunDate($now->toDateTime(), 0, true, $now->timezoneName));

        return $rule->schedule_ran_at === null
            ? $previous->greaterThan($now->subMinutes(15))
            : $previous->greaterThan(CarbonImmutable::instance($rule->schedule_ran_at));
    }

    private function turn(AutomationRule $rule): int
    {
        // An agent with nothing to narrow it would act on every open lead; the API refuses one, and this refuses it too.
        if (empty($rule->conditions)) {
            return 0;
        }

        $days = max(1, (int) ($rule->schedule['repeat_after_days'] ?? 1));
        $closed = array_map(fn (LeadStatus $s) => $s->value, array_filter(LeadStatus::cases(), fn (LeadStatus $s) => $s->isClosed()));

        // An hour of slack, so "once a day" is not pushed to every other day by the minutes a turn takes.
        $handled = AutomationRun::query()
            ->select('lead_id')
            ->where('automation_rule_id', $rule->id)
            ->whereIn('outcome', ['applied', 'failed'])
            ->where('created_at', '>', now()->subDays($days)->addHour());

        $acted = 0;

        Lead::query()
            ->whereNotIn('status', $closed)
            // An enquiry from long ago is nobody's to chase automatically.
            ->whereNull('history_imported_at')
            ->whereNotIn('id', $handled)
            ->chunkById(200, function ($leads) use ($rule, &$acted) {
                foreach ($leads as $lead) {
                    if (! $this->conditions->evaluate($lead, $rule->conditions, [], $rule->condition_match ?? ConditionEvaluator::MATCH_ALL)['matched']) {
                        continue;
                    }

                    $this->engine->runFor($rule, new LeadSignal($lead, AutomationRule::TRIGGER_SCHEDULE));

                    if (++$acted >= self::PER_RUN) {
                        return false;
                    }
                }
            });

        return $acted;
    }
}
