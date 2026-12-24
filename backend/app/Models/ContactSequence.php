<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One workspace's (or project's) rule for how many times, and how far apart, a lead is tried before a manager hears of it. */
class ContactSequence extends Model
{
    use BelongsToTenant, HasUuid;

    protected $fillable = ['project_id', 'name', 'is_enabled', 'first_due_minutes', 'gaps', 'max_attempts', 'working_hours_only', 'missed_grace_minutes', 'max_missed', 'message_template', 'opt_out_footer', 'step_messages', 'version', 'updated_by'];

    /** What a workspace gets when it says nothing: gentle in the first day, then daily. */
    public const DEFAULT_GAPS = [180, 1440, 2880, 4320];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'working_hours_only' => 'boolean',
            'gaps' => 'array',
            'step_messages' => 'array',
            'first_due_minutes' => 'integer',
            'max_attempts' => 'integer',
            'missed_grace_minutes' => 'integer',
            'max_missed' => 'integer',
            'version' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The wording chosen for ONE attempt (1-based), or null when that attempt has none of its own and the general
     * wording applies. A blank entry is "no wording of its own", never an empty message.
     */
    public function messageForAttempt(int $attempt): ?string
    {
        $own = ((array) $this->step_messages)[max(1, $attempt) - 1] ?? null;

        return is_string($own) && trim($own) !== '' ? $own : null;
    }

    /** Minutes to wait after the Nth unanswered attempt (1-based); the last gap repeats. */
    public function gapAfter(int $attempt): int
    {
        $gaps = array_values(array_filter(array_map('intval', (array) $this->gaps), fn (int $m) => $m > 0)) ?: self::DEFAULT_GAPS;

        return $gaps[min(max(1, $attempt), count($gaps)) - 1];
    }
}
