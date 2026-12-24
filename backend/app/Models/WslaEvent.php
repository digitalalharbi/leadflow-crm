<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One normalized WSLA event the pipeline handled. See the migration for what is, and is not, kept. */
class WslaEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const NEEDS_ASSIGNMENT = 'needs_assignment';

    protected $fillable = [
        'integration_id', 'kind', 'dedupe_key', 'provider_message_id', 'outcome', 'reason', 'lead_id', 'sender_key', 'message_type',
        'message_status', 'body', 'candidate_lead_ids', 'is_test', 'occurred_at', 'resolved_at', 'resolved_by',
    ];

    protected $hidden = ['body'];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return ['candidate_lead_ids' => 'array', 'is_test' => 'boolean', 'occurred_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
