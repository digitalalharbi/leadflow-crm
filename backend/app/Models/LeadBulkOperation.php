<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A bulk action over many leads that runs in the background: who asked, what, how far it got. */
class LeadBulkOperation extends Model
{
    use BelongsToTenant;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $fillable = [
        'user_id', 'action', 'params', 'lead_ids', 'company', 'status', 'total', 'processed', 'done',
        'skipped', 'error', 'started_at', 'finished_at',
    ];

    protected $hidden = ['lead_ids'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'lead_ids' => 'array',
            'skipped' => 'array',
            'total' => 'integer',
            'processed' => 'integer',
            'done' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $op) => $op->uuid ??= (string) Str::uuid());
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::DONE, self::FAILED], true);
    }
}
