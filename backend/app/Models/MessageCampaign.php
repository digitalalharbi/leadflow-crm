<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One saved email sent to one audience of leads, only after a person approved that audience. */
class MessageCampaign extends Model
{
    use BelongsToTenant, HasUuid;

    protected $fillable = ['name', 'message_template_id', 'filters', 'status', 'audience_count', 'queued_count', 'skipped_count', 'created_by', 'approved_by', 'approved_at', 'scheduled_at', 'finished_at'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'approved_at' => 'datetime', 'scheduled_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }
}
