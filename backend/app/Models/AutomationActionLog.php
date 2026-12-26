<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing automation did, is waiting to do, or decided not to — the row the
 * Action History shows. Written by the engine for every action of every rule,
 * and updated when a waiting step finally runs, so a manager reading it sees
 * "10:32 أحمد · ترحيب · واتساب · أُرسل" rather than reconstructing it.
 */
class AutomationActionLog extends Model
{
    use BelongsToTenant, HasUuid;

    public const COMPLETED = 'completed';

    public const WAITING = 'waiting';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const NEEDS_HUMAN = 'needs_human';

    /** The first channel failed and the other one reached the customer. */
    public const RECOVERED = 'recovered';

    public const RESULTS = [self::COMPLETED, self::WAITING, self::FAILED, self::SKIPPED, self::NEEDS_HUMAN, self::RECOVERED];

    protected $fillable = [
        'lead_id', 'automation_rule_id', 'scheduled_action_id', 'rule_name', 'trigger', 'action_type',
        'channel', 'mode', 'result', 'before', 'after', 'description', 'happened_at', 'action', 'decided_by', 'decided_at',
        'failure_group', 'attempts', 'next_retry_at', 'attempt_trail',
    ];

    protected function casts(): array
    {
        return ['happened_at' => 'datetime', 'action' => 'array', 'decided_at' => 'datetime', 'next_retry_at' => 'datetime', 'attempt_trail' => 'array'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }

    /** A recommendation a person has not yet answered. A hand-off is also "needs a human", and is not one. */
    public function awaitsDecision(): bool
    {
        return $this->result === self::NEEDS_HUMAN && $this->mode === AutomationRule::MODE_RECOMMEND
            && $this->action !== null && $this->decided_at === null;
    }

    public function canRetry(): bool
    {
        return $this->result === self::FAILED && $this->action !== null && $this->decided_at === null;
    }

    /** Which channel an action speaks on, for the history's channel column. */
    public static function channelFor(array $action): ?string
    {
        return match ($action['type'] ?? null) {
            'send_whatsapp', 'share_report', 'ask_qualification', 'request_appointment', 'start_nurture' => 'whatsapp',
            'send_email' => 'email',
            'share_file' => ($action['channel'] ?? 'whatsapp') === 'email' ? 'email' : 'whatsapp',
            'notify', 'hand_off' => 'team',
            'create_call_task' => 'call',
            default => null,
        };
    }
}
