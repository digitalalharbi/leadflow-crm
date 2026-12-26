<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** The first count of an attention row in a workspace day (the baseline the rest of the day is measured against). */
class AttentionSnapshot extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'attention_snapshots';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['day' => 'date:Y-m-d', 'seen_at' => 'datetime'];
    }
}
