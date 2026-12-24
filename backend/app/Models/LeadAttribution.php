<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\ProjectScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One version of where a lead came from. Never edited once superseded. See the migration. */
class LeadAttribution extends Model
{
    use BelongsToTenant;

    public const VERIFIED = 'verified';

    public const INFERRED = 'inferred';

    public const UNATTRIBUTED = 'unattributed';

    protected static function booted(): void
    {
        static::addGlobalScope(new ProjectScope);
        static::addGlobalScope(new CompanyScope);
    }

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['is_current' => 'boolean', 'first_touch' => 'array', 'credited_touch' => 'array', 'computed_at' => 'datetime', 'superseded_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }
}
