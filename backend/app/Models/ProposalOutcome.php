<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ProposalOutcome extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'before_from' => 'date:Y-m-d', 'before_to' => 'date:Y-m-d', 'after_from' => 'date:Y-m-d', 'after_to' => 'date:Y-m-d',
            'measure_at' => 'datetime', 'measured_at' => 'datetime',
        ];
    }
}
