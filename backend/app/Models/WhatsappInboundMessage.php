<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One message a customer really sent. See the migration for what is, and is not, in here. */
class WhatsappInboundMessage extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'integration_id', 'provider', 'provider_message_id', 'sender_key', 'opens_conversation', 'message_type', 'lead_id', 'lead_created',
        'tracking_link_id', 'attribution_status', 'attribution_basis', 'reference', 'referral', 'is_test', 'received_at',
    ];

    protected function casts(): array
    {
        return ['opens_conversation' => 'boolean', 'lead_created' => 'boolean', 'is_test' => 'boolean', 'referral' => 'array', 'received_at' => 'datetime'];
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(TrackingLink::class, 'tracking_link_id')->withTrashed();
    }
}
