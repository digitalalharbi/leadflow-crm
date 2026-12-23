<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One decision of the auto-reply engine about one customer message. */
class InboxAutoReply extends Model
{
    use BelongsToTenant;

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const SKIPPED = 'skipped';

    public const STOPPED = 'stopped';

    protected $table = 'inbox_auto_replies';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['run_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function resolve(string $status, ?string $reason = null, ?int $messageId = null): void
    {
        $this->forceFill([
            'status' => $status,
            'reason' => $reason,
            'lead_message_id' => $messageId ?? $this->lead_message_id,
            'resolved_at' => now(),
        ])->save();
    }
}
