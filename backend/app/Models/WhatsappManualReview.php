<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A WhatsApp message whose outcome nobody can prove: the provider may or may not have accepted it.
 *
 * It is never sent again and never moved to another channel on a guess. A person looks at the provider's own record
 * and says "it left" or "it did not", and only the second lets the message be sent again.
 */
class WhatsappManualReview extends Model
{
    use BelongsToTenant, HasUuid;

    public const UNKNOWN_OUTCOME = 'unknown_outcome';

    public const STALE_CLAIM = 'stale_claim';

    public const OPEN = 'open';

    public const RESOLVED_SENT = 'resolved_sent';

    public const RESOLVED_NOT_SENT = 'resolved_not_sent';

    protected $fillable = ['lead_message_id', 'integration_id', 'log_reference', 'reason', 'status', 'resolved_by', 'resolved_at'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(LeadMessage::class, 'lead_message_id');
    }
}
