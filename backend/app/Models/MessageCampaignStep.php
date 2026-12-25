<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One follow-up of a campaign. It writes a draft when due; a person approves the draft before anything is sent. */
class MessageCampaignStep extends Model
{
    use BelongsToTenant, HasUuid;

    public const MAX_STEPS = 3;

    protected $fillable = ['message_campaign_id', 'position', 'message_template_id', 'delay_hours', 'follow_up_campaign_id', 'drafted_at'];

    protected function casts(): array
    {
        return ['drafted_at' => 'datetime'];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MessageCampaign::class, 'message_campaign_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }

    public function followUp(): BelongsTo
    {
        return $this->belongsTo(MessageCampaign::class, 'follow_up_campaign_id');
    }
}
