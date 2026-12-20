<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** A saved report layout a workspace starts new reports from: components, order, audiences and chosen figures. */
class ReportLayout extends Model
{
    use BelongsToTenant, HasUuid;

    protected $fillable = ['name', 'layout', 'compare', 'days', 'created_by'];

    protected function casts(): array
    {
        return ['layout' => 'array', 'compare' => 'boolean', 'days' => 'integer'];
    }
}
