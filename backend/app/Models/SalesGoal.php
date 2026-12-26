<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A month's sales target for one person, or for the team when `user_id` is null. */
class SalesGoal extends Model
{
    use BelongsToTenant, HasUuid;

    public const METRICS = ['won', 'revenue'];

    protected $fillable = ['user_id', 'sales_team_id', 'period', 'metric', 'target', 'created_by'];

    protected function casts(): array
    {
        return ['period' => 'date', 'target' => 'integer'];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(SalesTeam::class, 'sales_team_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
