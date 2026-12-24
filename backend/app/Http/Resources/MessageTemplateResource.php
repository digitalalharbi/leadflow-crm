<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'subject' => $this->subject,
            'body' => $this->body,
            'design' => $this->design,
            'channel' => $this->channel?->value,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
            'meta_template_name' => $this->meta_template_name,
            'meta_language' => $this->meta_language,
            'meta_parameters' => $this->meta_parameters ?? [],
            'purpose' => $this->purpose,
            'project_id' => $this->project?->uuid,
            'project_name' => $this->project?->name,
            'language' => $this->language,
            'stage' => $this->stage,
            'audience' => $this->audience,
            // Whether this message can start a conversation, which is the one
            // thing the screen needs to know about it.
            'can_start_conversation' => $this->canStartConversation(),
            'approval_status' => $this->approval_status,
            'provider_validation' => $this->provider_validation,
            'approval_reason' => $this->approval_reason,
            'approval_changed_at' => $this->approval_changed_at?->toIso8601String(),
            'library_key' => $this->library_key,
            'used_by_rules' => $this->resource->getAttribute('used_by_rules') ?? [],
        ];
    }
}
