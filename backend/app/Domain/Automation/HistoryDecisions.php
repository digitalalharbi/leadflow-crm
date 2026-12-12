<?php

namespace App\Domain\Automation;

use App\Models\AutomationActionLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

/**
 * A person answering the history: approve a recommendation, set it aside, or try a failed step again.
 *
 * The row is claimed before anything happens, so two people (or a double click) get one action between them.
 * Running goes through the same executor and guardrails as a rule: approval is permission to try, not to bypass.
 */
class HistoryDecisions
{
    public function __construct(private ActionExecutor $executor, private AuditLogger $audit) {}

    public function approve(AutomationActionLog $log, User $by): AutomationActionLog
    {
        $this->require($log->awaitsDecision());

        return $this->run($log, $by, 'automation.recommendation_approved');
    }

    public function retry(AutomationActionLog $log, User $by): AutomationActionLog
    {
        $this->require($log->canRetry());

        return $this->run($log, $by, 'automation.action_retried');
    }

    public function ignore(AutomationActionLog $log, User $by): AutomationActionLog
    {
        $this->require($log->awaitsDecision() || $log->canRetry());
        $this->claim($log, $by);
        $log->forceFill(['result' => AutomationActionLog::SKIPPED, 'description' => 'تجاهله '.$by->name.' — '.ActionWords::for($log->action)])->save();
        $this->audit->log('automation.entry_ignored', $by, $log->lead, ['entry' => $log->uuid]);

        return $log;
    }

    private function run(AutomationActionLog $log, User $by, string $event): AutomationActionLog
    {
        $this->claim($log, $by);

        $action = ['delay_minutes' => 0, 'rule_name' => $log->rule_name] + (array) $log->action;
        $action['delay_minutes'] = 0;
        $result = $this->executor->execute($log->lead, $action);
        $ok = (bool) ($result['ok'] ?? false);

        $log->forceFill([
            // Failed again is open to another try; anything else is settled.
            'result' => $ok ? ($result['result'] ?? AutomationActionLog::COMPLETED) : AutomationActionLog::FAILED,
            'description' => $result['description'] ?? $log->description,
            'before' => $result['before'] ?? $log->before,
            'after' => $result['after'] ?? $log->after,
            'decided_at' => $ok ? $log->decided_at : null,
            'happened_at' => now(),
        ])->save();

        $this->audit->log($event, $by, $log->lead, ['entry' => $log->uuid, 'ok' => $ok]);

        return $log;
    }

    private function claim(AutomationActionLog $log, User $by): void
    {
        $now = now();
        $claimed = AutomationActionLog::query()->whereKey($log->id)->whereNull('decided_at')
            ->update(['decided_at' => $now, 'decided_by' => $by->id]);

        $this->require($claimed === 1);
        $log->forceFill(['decided_at' => $now, 'decided_by' => $by->id])->syncOriginal();
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['entry' => 'This entry is no longer waiting for a decision.']);
        }
    }
}
