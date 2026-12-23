<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One applied repair of historical data, with the previous values it can be put back from. Tenant-scoped. */
class DataRepair extends Model
{
    use BelongsToTenant, HasUuid;

    public const APPLIED = 'applied';

    public const UNDONE = 'undone';

    /** How long one press can still undo it. */
    public const UNDO_DAYS = 30;

    protected $fillable = ['kind', 'subject_key', 'subject_label', 'status', 'edits', 'moved', 'notes', 'applied_by', 'applied_at', 'expires_at', 'undone_by', 'undone_at'];

    protected function casts(): array
    {
        return ['edits' => 'array', 'moved' => 'array', 'notes' => 'array', 'applied_at' => 'datetime', 'expires_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function canUndo(): bool
    {
        return $this->status === self::APPLIED && $this->expires_at->isFuture();
    }
}
