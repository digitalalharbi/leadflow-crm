<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A pulled row that could not be ingested: its id and the reason, never its contents. */
class PullFailure extends Model
{
    use BelongsToTenant;

    protected $fillable = ['integration_id', 'row_key', 'error', 'attempts', 'first_failed_at', 'last_failed_at'];

    protected function casts(): array
    {
        return ['first_failed_at' => 'datetime', 'last_failed_at' => 'datetime'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }
}
