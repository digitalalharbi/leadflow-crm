<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\ProjectScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing that arrived at the door, filed or not. See the migration for why this sits under `lead_source_events`.
 * The payload is hidden from every response: it is for the person debugging an integration, never for a screen.
 */
class IntakeEvent extends Model
{
    use BelongsToTenant, HasUuid;

    public const ACCEPTED = 'accepted';

    public const RE_ENGAGED = 're_engaged';

    public const REJECTED = 'rejected';

    public const UNMAPPED = 'unmapped';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    protected static function booted(): void
    {
        static::addGlobalScope(new ProjectScope);
        static::addGlobalScope(new CompanyScope);
    }

    protected $guarded = ['id', 'uuid', 'tenant_id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'click_ids' => 'array', 'evidence' => 'array', 'payload' => 'array',
            'occurred_at' => 'datetime', 'received_at' => 'datetime', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime',
            'payload_purged_at' => 'datetime', 'retention_until' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }
}
