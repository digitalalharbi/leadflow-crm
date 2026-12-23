<?php

namespace App\Domain\Automation;

use App\Domain\Notifications\ImportantAlerts;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\TenantSetting;
use Illuminate\Support\Carbon;

/**
 * A rule's own ceiling on actions per day, set by the workspace.
 *
 * Apart from the guardrails: those protect one customer from too many messages; this protects the
 * workspace from one rule that matched far more leads than its author expected. "Today" is the
 * workspace's day, not the server's. Only what a rule actually carried out counts — a step held
 * back, waiting, skipped or failed does not use up the allowance.
 */
class RuleDailyCap
{
    /** What the cap counts: an action that happened. */
    private const COUNTED = [AutomationActionLog::COMPLETED, AutomationActionLog::RECOVERED, AutomationActionLog::NEEDS_HUMAN];

    public static function used(AutomationRule $rule): int
    {
        return AutomationActionLog::query()
            ->where('automation_rule_id', $rule->id)
            ->where('mode', AutomationRule::MODE_AUTO)
            ->whereIn('result', self::COUNTED)
            ->where('happened_at', '>=', self::startOfDay($rule))
            ->count();
    }

    public static function reached(AutomationRule $rule): bool
    {
        $cap = (int) $rule->daily_action_cap;

        return $cap > 0 && self::used($rule) >= $cap;
    }

    /**
     * Tell the managers, once for this rule and this workspace day, that the allowance is spent. Safe to call at every
     * place that checks the cap: the gate keeps all but the first quiet.
     */
    public static function announceIfReached(AutomationRule $rule): void
    {
        if (self::reached($rule)) {
            ImportantAlerts::ruleDailyCapReached($rule, self::startOfDay($rule)->toDateString());
        }
    }

    /** @return array{cap:?int, used:int, left:?int} */
    public static function state(AutomationRule $rule): array
    {
        $cap = $rule->daily_action_cap ? (int) $rule->daily_action_cap : null;
        $used = $cap === null ? 0 : self::used($rule);

        return ['cap' => $cap, 'used' => $used, 'left' => $cap === null ? null : max(0, $cap - $used)];
    }

    public static function words(AutomationRule $rule): string
    {
        return "بلغت القاعدة سقفها اليومي ({$rule->daily_action_cap}) — يُستأنف غدًا.";
    }

    public static function startOfDay(AutomationRule $rule): Carbon
    {
        $tz = TenantSetting::withoutGlobalScopes()->where('tenant_id', $rule->tenant_id)->value('timezone') ?: config('app.timezone');

        return now($tz)->startOfDay()->utc();
    }
}
