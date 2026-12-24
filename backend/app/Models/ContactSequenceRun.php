<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One lead going through a sequence. At most one is active per lead (a partial unique index says so). */
class ContactSequenceRun extends Model
{
    use BelongsToTenant, HasUuid;

    public const ACTIVE = 'active';

    public const COMPLETED = 'completed';

    public const STOPPED = 'stopped';

    public const EXHAUSTED = 'exhausted';

    public const FAILED = 'failed';

    protected $fillable = [
        'lead_id', 'contact_sequence_id', 'sequence_version', 'status', 'stop_reason', 'attempts', 'missed',
        'next_due_at', 'follow_up_id', 'fence', 'failures', 'retry_at', 'last_error', 'started_at', 'ended_at',
    ];

    protected function casts(): array
    {
        return ['next_due_at' => 'datetime', 'retry_at' => 'datetime', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function sequence(): BelongsTo
    {
        return $this->belongsTo(ContactSequence::class, 'contact_sequence_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ContactSequenceStep::class);
    }
}
