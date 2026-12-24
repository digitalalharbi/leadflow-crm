<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person, once per workspace. Their enquiries are `leads`, one per project. Holds identity only (the normalised phone or
 * email); everything about an opportunity (stage, owner, source) stays on the lead.
 */
class Contact extends Model
{
    use BelongsToTenant, HasUuid;

    protected $guarded = ['id', 'uuid', 'tenant_id'];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime'];
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }
}
