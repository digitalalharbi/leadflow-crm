<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step of closing a deal for one customer: the offer made, the unit booked, the sale closed. */
class DealStep extends Model
{
    use BelongsToTenant, HasUuid;

    public const KINDS = ['offer', 'booking', 'closing'];

    protected $fillable = ['lead_id', 'project_id', 'property_id', 'reservation_id', 'kind', 'status', 'amount_minor', 'valid_until', 'reason', 'note', 'created_by', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'valid_until' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class)->withTrashed();
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
