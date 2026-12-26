<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * What to do about a signal, who should do it, and whether it worked.
 *
 * The contract: signal (kind, ref) → reason → action → suggested owner (a role, optionally a person) → status
 * (proposed, approved, executed, dismissed) → one metric (a `LeadCounters` rule) measured at approval and again
 * after execution. A change here never sends, spends, grants or deletes by itself: a sensitive action only records
 * that a person approved and carried it out inside Mohtam.
 */
class RecommendedAction extends Model
{
    use BelongsToTenant, HasUuid;

    public const PROPOSED = 'proposed';

    public const APPROVED = 'approved';

    public const EXECUTED = 'executed';

    public const DISMISSED = 'dismissed';

    protected $fillable = [
        'project_id', 'scope_kind', 'scope_ref', 'signal_kind', 'signal_ref', 'reason', 'action', 'sensitive', 'owner_role', 'owner_user_id', 'status',
        'metric', 'baseline', 'baseline_at', 'after', 'measured_at', 'proposed_by_user_id', 'decided_by', 'decided_at', 'executed_by', 'executed_at',
    ];

    protected function casts(): array
    {
        return ['sensitive' => 'boolean', 'baseline_at' => 'datetime', 'measured_at' => 'datetime', 'decided_at' => 'datetime', 'executed_at' => 'datetime'];
    }
}
