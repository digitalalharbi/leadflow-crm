<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One retrospective read of a source since a chosen date, with its checkpoint and before/after counts. */
class IntegrationCatchup extends Model
{
    use BelongsToTenant, HasUuid;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** The pass ended without an error but its rows do not add up: what the source returned is not all accounted for. Never reported as done. */
    public const UNRECONCILED = 'unreconciled';

    /** A run that has not moved for this long is treated as dead (a stopped worker), and may be resumed. */
    public const STALL_MINUTES = 20;

    protected $fillable = [
        'integration_id', 'requested_by', 'since_at', 'status', 'checkpoint_at', 'fetched', 'processed', 'created', 'duplicates',
        'skipped', 'failed', 'attempts', 'before_counts', 'after_counts', 'last_error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'since_at' => 'datetime', 'checkpoint_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
            'before_counts' => 'array', 'after_counts' => 'array',
        ];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function isStalled(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true) && $this->updated_at !== null && $this->updated_at->lt(now()->subMinutes(self::STALL_MINUTES));
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true) && ! $this->isStalled();
    }
}
