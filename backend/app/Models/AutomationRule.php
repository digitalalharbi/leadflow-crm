<?php

namespace App\Models;

use App\Domain\Automation\RuleConflicts;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One tenant's "when this happens, do that".
 *
 * Soft-deleted rather than removed: a trace from last month refers to the rule
 * that ran, and a hard delete would turn that into "rule #12, which no longer
 * exists" exactly when someone is trying to understand what the system did.
 */
class AutomationRule extends Model
{
    use BelongsToTenant, HasUuid, SoftDeletes;

    /** Do it. */
    public const MODE_AUTO = 'auto';

    /** Tell the lead's owner what it would do, and let them decide. */
    public const MODE_RECOMMEND = 'recommend';

    /** Only write down what it would have done. */
    public const MODE_MONITOR = 'monitor';

    public const MODES = [self::MODE_AUTO, self::MODE_RECOMMEND, self::MODE_MONITOR];

    /** The trigger of a rule that runs on a timetable, over the leads its conditions pick. */
    public const TRIGGER_SCHEDULE = 'lead.schedule';

    protected $fillable = [
        'name', 'trigger', 'template_key', 'is_enabled', 'mode', 'priority',
        'stops_processing', 'daily_action_cap', 'conditions', 'condition_match', 'actions', 'else_actions', 'created_by', 'schedule',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'stops_processing' => 'boolean',
            'conditions' => 'array',
            'actions' => 'array',
            'else_actions' => 'array',
            'last_matched_at' => 'datetime',
            'schedule' => 'array',
            'schedule_ran_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * What the rule DOES, as one fingerprint. An approval is for this behaviour: change the trigger, a condition,
     * an action, the mode or the timetable and the rule needs looking at again before it runs over real leads.
     * Name, priority and the daily ceiling are not behaviour and do not reset an approval.
     */
    public function behaviourHash(): string
    {
        return hash('sha256', json_encode([
            $this->trigger, $this->condition_match ?? 'all', $this->conditions ?? [], $this->actions ?? [],
            $this->else_actions ?? [], $this->mode ?? self::MODE_AUTO, $this->schedule ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Whether an admin has seen the preview of exactly this behaviour and approved it. */
    /** Whether the rule, as it now reads, can send to a customer in any branch. */
    public function reachesCustomers(): bool
    {
        foreach (array_merge((array) $this->actions, (array) $this->else_actions) as $action) {
            $type = $action['type'] ?? '';

            if (isset(RuleConflicts::MESSAGE_ACTIONS[$type]) || $type === 'share_report' || ($type === 'share_file' && ($action['send'] ?? true))) {
                return true;
            }
        }

        return false;
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null && $this->approved_hash === $this->behaviourHash();
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function runs()
    {
        return $this->hasMany(AutomationRun::class);
    }

    /** Enabled rules for one trigger, in the order they must run. */
    public function scopeForTrigger($query, string $trigger)
    {
        return $query->where('trigger', $trigger)
            ->where('is_enabled', true)
            ->orderBy('priority')
            ->orderBy('id');
    }
}
