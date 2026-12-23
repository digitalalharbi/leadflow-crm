<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One pull from a source that had something to say: what arrived, or why nothing could. */
class IntegrationSyncRun extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['integration_id', 'fetched', 'created', 'duplicates', 'updated', 'skipped', 'pages', 'window_from', 'failed', 'error', 'ran_at'];

    protected function casts(): array
    {
        return ['ran_at' => 'datetime', 'window_from' => 'datetime'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }
}
