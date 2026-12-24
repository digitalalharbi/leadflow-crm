<?php

namespace App\Http\Resources;

use App\Models\TrackingLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrackingLink */
class TrackingLinkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'token' => $this->token,
            'url' => $this->url(),
            'name' => $this->name,
            'kind' => $this->kind,
            'mode' => $this->mode ?? 'redirect',
            'landing_form' => $this->whenLoaded('landingForm', fn () => $this->landingForm ? ['id' => $this->landingForm->uuid, 'name' => $this->landingForm->name, 'status' => $this->landingForm->status] : null),
            'custom_params' => $this->custom_params ?? (object) [],
            'landing_url' => ($this->mode ?? 'redirect') === 'landing' ? rtrim((string) config('app.frontend_url', config('app.url')), '/').'/l/'.$this->token : null,
            'channel' => $this->channel,
            'project' => $this->whenLoaded('project', fn () => $this->project ? ['id' => $this->project->uuid, 'name' => $this->project->name] : null),
            'property' => $this->whenLoaded('property', fn () => $this->property ? ['id' => $this->property->uuid, 'code' => $this->property->code] : null),
            'campaign' => $this->whenLoaded('campaign', fn () => $this->campaign ? ['id' => $this->campaign->uuid, 'name' => $this->campaign->name] : null),
            'ad' => $this->whenLoaded('ad', fn () => $this->ad ? ['id' => $this->ad->uuid, 'name' => $this->ad->name] : null),
            'creative' => $this->whenLoaded('creative', fn () => $this->creative ? ['id' => $this->creative->uuid, 'name' => $this->creative->name] : null),
            'rep' => $this->whenLoaded('rep', fn () => $this->rep ? ['id' => $this->rep->uuid, 'name' => $this->rep->name] : null),
            'partner' => $this->whenLoaded('partner', fn () => $this->partner ? ['id' => $this->partner->uuid, 'name' => $this->partner->name, 'type' => $this->partner->type] : null),
            'placement' => $this->placement,
            'landing_page' => $this->landing_page,
            'branch' => $this->branch,
            'destination_url' => $this->destination_url,
            'destination_type' => $this->destination_type,
            'destination_host' => $this->destination_url ? (parse_url($this->destination_url, PHP_URL_HOST) ?: null) : null,
            // What the marketer SAID this link is for. It is a declaration, never a verification: only a campaign matched to one the
            // platform itself synced says anything the provider has confirmed, and even that confirms the campaign, not the clicks.
            'link_source' => $this->link_source ? ['kind' => 'declared'] + array_diff_key((array) $this->link_source, ['declared_by' => 1]) : null,
            'provider_campaign_matched' => $this->whenLoaded('campaign', fn () => $this->campaign !== null && filled($this->campaign->external_id)),
            'whatsapp' => $this->wa_ref ? ['number' => $this->wa_number, 'text' => $this->wa_text, 'ref' => $this->wa_ref] : null,
            'revision' => (int) $this->revision,
            'utm' => array_filter([
                'source' => $this->utm_source, 'medium' => $this->utm_medium, 'campaign' => $this->utm_campaign,
                'term' => $this->utm_term, 'content' => $this->utm_content,
            ], fn ($v) => filled($v)),
            'is_active' => (bool) $this->is_active,
            'is_live' => $this->isLive(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
