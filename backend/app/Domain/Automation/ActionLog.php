<?php

namespace App\Domain\Automation;

use App\Domain\Notifications\ImportantAlerts;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use Illuminate\Support\Facades\Log;

/**
 * Writes the Action History. Never allowed to cost the action it records: a
 * history row that cannot be written is logged and dropped.
 */
class ActionLog
{
    public function record(Lead $lead, ?AutomationRule $rule, ?string $trigger, array $action, string $result, array $extra = [], string $mode = 'auto'): ?AutomationActionLog
    {
        if ($result === AutomationActionLog::FAILED && ($extra['alert'] ?? true)) {
            // Told once per rule per day, to the managers — not once per lead.
            ImportantAlerts::automationFailed($rule?->id, $rule?->name ?? ($action['rule_name'] ?? null), $extra['description'] ?? null);
        }

        try {
            return AutomationActionLog::create([
                'lead_id' => $lead->id,
                'automation_rule_id' => $rule?->id,
                'scheduled_action_id' => $extra['scheduled_action_id'] ?? null,
                'rule_name' => $rule?->name ?? ($action['rule_name'] ?? null),
                'trigger' => $trigger,
                'action_type' => (string) ($action['type'] ?? 'unknown'),
                // The channel that actually carried it when the step says so (a nurture that fell back to email is email).
                'channel' => $extra['channel'] ?? AutomationActionLog::channelFor($action),
                'mode' => $mode,
                'result' => $result,
                'action' => $action,
                'before' => isset($extra['before']) ? mb_substr((string) $extra['before'], 0, 120) : null,
                'after' => isset($extra['after']) ? mb_substr((string) $extra['after'], 0, 120) : null,
                'description' => $extra['description'] ?? null,
                'happened_at' => $extra['happened_at'] ?? now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('automation.history_write_failed', ['lead' => $lead->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** What an executed action reported, as a history row. */
    public function fromResult(Lead $lead, ?AutomationRule $rule, ?string $trigger, array $action, array $result): void
    {
        $outcome = self::resultFor($action, $result);
        $failed = $outcome === AutomationActionLog::FAILED;

        $row = $this->record($lead, $rule, $trigger, $action, $outcome, [
            'before' => $result['before'] ?? null,
            'after' => $result['after'] ?? null,
            'description' => $result['description'] ?? null,
            'channel' => ($result['ok'] ?? false) ? ($result['channel'] ?? null) : null,
            // A failure that is about to be tried again is not yet news.
            'alert' => ! $failed,
        ]);

        if ($failed && $row) {
            $this->afterFailure($lead, $rule, $row, $action, (string) ($result['description'] ?? ''), alertIfFinal: true);
        }
    }

    /**
     * Classify a failed row and, when time can fix it, put it back on the clock. A final failure is told once.
     *
     * @param  array<string,mixed>  $action
     */
    private function afterFailure(Lead $lead, ?AutomationRule $rule, AutomationActionLog $row, array $action, string $why, bool $alertIfFinal): void
    {
        try {
            if (app(Retries::class)->schedule($lead, $row, $action, $why)) {
                return;
            }
        } catch (\Throwable $e) {
            Log::error('automation.retry_schedule_failed', ['row' => $row->id, 'error' => $e->getMessage()]);
        }

        if ($alertIfFinal) {
            ImportantAlerts::automationFailed($rule?->id, $rule?->name ?? ($action['rule_name'] ?? null), $why ?: null);
        }
    }

    /** A waiting step that has now run (or will not), on the row that said it was waiting. */
    public function resolveScheduled(int $scheduledActionId, array $action, array $result, ?string $cancelledBecause = null, bool $retry = true): void
    {
        $row = AutomationActionLog::withoutGlobalScopes()->where('scheduled_action_id', $scheduledActionId)->first();

        if (! $row) {
            return;
        }

        $row->forceFill([
            'result' => $cancelledBecause !== null ? AutomationActionLog::SKIPPED : self::resultFor($action, $result),
            'description' => $cancelledBecause ?? ($result['description'] ?? $row->description),
            'channel' => $cancelledBecause === null && ($result['ok'] ?? false) && filled($result['channel'] ?? null) ? $result['channel'] : $row->channel,
            'before' => $result['before'] ?? $row->before,
            'after' => $result['after'] ?? $row->after,
            'happened_at' => now(),
            'next_retry_at' => null,
        ])->save();

        // A step that failed on the clock gets the same second chance as one that failed at once.
        if ($retry && $cancelledBecause === null && $row->result === AutomationActionLog::FAILED) {
            $lead = Lead::withoutGlobalScopes()->find($row->lead_id);

            if ($lead) {
                $this->afterFailure($lead, $row->rule, $row, $action, (string) ($result['description'] ?? ''), alertIfFinal: (int) $row->attempts > 1);
            }
        }
    }

    private static function resultFor(array $action, array $result): string
    {
        if (! ($result['ok'] ?? false)) {
            return AutomationActionLog::FAILED;
        }

        return $result['result'] ?? (($action['type'] ?? null) === 'hand_off' && ($result['handed_off'] ?? false)
            ? AutomationActionLog::NEEDS_HUMAN
            : AutomationActionLog::COMPLETED);
    }
}
