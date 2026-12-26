<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Import extends Model
{
    use BelongsToTenant, HasFactory, HasUuid;

    public const PENDING = 'pending';

    public const MAPPING = 'mapping';

    public const PROCESSING = 'processing';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    /** A file of old enquiries: analysed first, approved by a person, filed quietly under their own dates, and reversible. */
    public const HISTORY = 'history';

    protected $fillable = [
        'user_id', 'original_filename', 'path', 'status', 'headers', 'mapping',
        'defaults', 'total_rows', 'imported_rows', 'duplicate_rows', 'failed_rows',
        'error', 'completed_at', 'kind', 'dry_run_report', 'dry_run_at', 'approved_at', 'approved_by', 'rolled_back_at', 'rolled_back_leads',
    ];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'mapping' => 'array',
            'defaults' => 'array',
            'completed_at' => 'datetime',
            'dry_run_report' => 'array',
            'dry_run_at' => 'datetime',
            'approved_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
