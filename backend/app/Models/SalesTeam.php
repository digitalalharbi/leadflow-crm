<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A named group of people in one workspace; a monthly goal can belong to it. */
class SalesTeam extends Model
{
    use BelongsToTenant, HasUuid;

    protected $fillable = ['name', 'created_by'];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'sales_team_members', 'sales_team_id', 'user_id')
            ->withPivot('tenant_id')->withTimestamps();
    }
}
