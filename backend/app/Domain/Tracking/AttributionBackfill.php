<?php

namespace App\Domain\Tracking;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Campaigns\AdPlatform;
use App\Domain\Campaigns\CampaignResolver;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use Illuminate\Support\Facades\DB;

/**
 * Re-attributes leads that arrived before the key reader learned the spelling their source used.
 *
 * The only evidence it uses is what the lead already stored: its own redacted payload and the payloads and
 * columns of its source events. A column is filled only when it is blank (a person's edit and an earlier,
 * better reading are never overwritten), nothing is guessed from a platform's name or a neighbouring lead,
 * and a second run over the same leads finds nothing to do. Always runs inside one tenant's context.
 */
class AttributionBackfill
{
    /** Columns it may fill. */
    public const COLUMNS = ['campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'click_id'];

    public function __construct(private CampaignResolver $campaigns) {}

    /** Paid-platform leads that could still gain something: no campaign row, or a blank id/name. */
    public function candidates(?string $platform = null)
    {
        $paid = $platform !== null ? PlatformCapabilities::valuesOf($platform) : PlatformCapabilities::paidValues();

        return Lead::query()->reorder()->whereIn('platform', $paid)->where(function ($q) {
            $q->whereNull('campaign_ref_id')
                ->orWhereRaw("coalesce(campaign_id,'') = '' and coalesce(campaign_name,'') = ''")
                ->orWhereRaw("coalesce(ad_id,'') = '' and coalesce(ad_name,'') = ''");
        });
    }

    /**
     * What this lead's own evidence says that its columns do not.
     *
     * @return array{fill:array<string,string>,from:?string}
     */
    public function evidence(Lead $lead, ?array $mapping = null): array
    {
        $mapping ??= $this->mappingFor((string) $lead->provider);
        $fill = [];
        $from = null;

        $sources = [['payload', (array) $lead->provider_payload]];

        foreach (LeadSourceEvent::query()->where('lead_id', $lead->id)->orderByDesc('received_at')->limit(5)->get() as $event) {
            $sources[] = ['source_event', (array) $event->payload + array_filter([
                'campaign_id' => $event->campaign_id, 'campaign_name' => $event->campaign_name,
                'adset_name' => $event->adset_name, 'ad_name' => $event->ad_name, 'form_name' => $event->form_name,
            ], fn ($v) => filled($v))];
        }

        foreach ($sources as [$label, $payload]) {
            foreach (AttributionKeys::extract($payload, $mapping) as $field => $value) {
                if (in_array($field, self::COLUMNS, true) && blank($lead->{$field}) && ! isset($fill[$field])) {
                    $fill[$field] = $value;
                    $from ??= $label;
                }
            }
        }

        // A lead that still names no campaign but names its ad or ad set: the platform's own structure (synced, or learned from
        // other leads that named both) says which campaign that ad belongs to. Ids only, never a name match.
        if (blank($lead->campaign_id) && blank($lead->campaign_name) && ! isset($fill['campaign_id']) && ! isset($fill['campaign_name'])) {
            $found = $this->structure($lead, $fill);

            if ($found !== []) {
                $fill += $found;
                $from = 'structure';
            }
        }

        return ['fill' => $fill, 'from' => $from];
    }

    /**
     * The campaign (and the ad set / ad names it was missing) that an ad id or an ad set id belongs to, when exactly one
     * campaign of this platform holds it. Two campaigns claiming the same id is a conflict, and the lead is left alone.
     *
     * @param  array<string,string>  $fill  what the payload already gave
     * @return array<string,string>
     */
    public function structure(Lead $lead, array $fill = []): array
    {
        $platform = AdPlatform::fromLeadPlatform($lead->platform)?->value;
        $adId = trim((string) ($lead->ad_id ?: ($fill['ad_id'] ?? '')));
        $adsetId = trim((string) ($lead->adset_id ?: ($fill['adset_id'] ?? '')));

        if ($platform === null || ($adId === '' && $adsetId === '')) {
            return [];
        }

        $campaigns = collect();
        $ad = null;
        $set = null;

        if ($adId !== '') {
            $ads = Ad::query()->where('external_id', $adId)->whereHas('campaign', fn ($q) => $q->where('platform', $platform))->with(['campaign', 'adSet'])->limit(3)->get();
            $ad = $ads->first();
            $campaigns = $ads->pluck('campaign')->filter();
        }

        if ($campaigns->isEmpty() && $adsetId !== '') {
            $sets = AdSet::query()->where('external_id', $adsetId)->whereHas('campaign', fn ($q) => $q->where('platform', $platform))->with('campaign')->limit(3)->get();
            $set = $sets->first();
            $campaigns = $sets->pluck('campaign')->filter();
        }

        if ($campaigns->unique('id')->count() !== 1) {
            return [];
        }

        $campaign = $campaigns->first();
        $found = array_filter([
            'campaign_id' => $campaign->external_id,
            'campaign_name' => $campaign->name,
            'adset_id' => blank($lead->adset_id) ? ($ad?->adSet?->external_id ?? $set?->external_id) : null,
            'adset_name' => blank($lead->adset_name) ? ($ad?->adSet?->name ?? $set?->name) : null,
            'ad_name' => blank($lead->ad_name) ? $ad?->name : null,
        ], fn ($v) => filled($v));

        // Only what the lead lacks, and nothing the payload already supplied.
        return array_diff_key($found, $fill);
    }

    /**
     * @return array{filled:array<string,string>,linked:bool,from:?string}
     */
    public function run(Lead $lead, bool $apply): array
    {
        $found = $this->evidence($lead);
        $result = ['filled' => $found['fill'], 'linked' => false, 'from' => $found['from']];

        $hadRef = $lead->campaign_ref_id !== null;

        if (! $apply) {
            // What a real run would link: the lead names a campaign (stored or just found) and has no row yet.
            $result['linked'] = ! $hadRef && AdPlatform::fromLeadPlatform($lead->platform) !== null
                && (filled($lead->campaign_id) || filled($lead->campaign_name) || isset($found['fill']['campaign_id']) || isset($found['fill']['campaign_name']));

            return $result;
        }

        DB::transaction(function () use ($lead, $found, &$result) {
            if ($found['fill'] !== []) {
                // A query-builder update: bookkeeping must not rescore the lead or write a timeline entry.
                Lead::query()->whereKey($lead->id)->update($found['fill']);
                $lead->forceFill($found['fill'])->syncOriginal();
            }

            if ($lead->campaign_ref_id === null) {
                $result['linked'] = $this->campaigns->linkLead($lead);
            }
        });

        return $result;
    }

    /**
     * A row the pull has already taken, read again: whatever it now says about the campaign that the lead lacks is added.
     * A source whose first rows lacked a field (or whose key reader was behind) is corrected by the next poll, not left for good.
     *
     * @return bool whether anything changed
     */
    public function enrich(Lead $lead, IncomingLead $incoming): bool
    {
        $facts = AttributionKeys::extract((array) $incoming->rawPayload) + array_filter([
            'campaign_id' => $incoming->campaignId, 'campaign_name' => $incoming->campaignName, 'adset_id' => $incoming->adsetId, 'adset_name' => $incoming->adsetName,
            'ad_id' => $incoming->adId, 'ad_name' => $incoming->adName, 'form_id' => $incoming->formId, 'form_name' => $incoming->formName,
        ], fn ($v) => filled($v));

        $fill = [];

        foreach ($facts as $field => $value) {
            if (in_array($field, self::COLUMNS, true) && blank($lead->{$field})) {
                $fill[$field] = $value;
            }
        }

        if ($fill === [] && $lead->campaign_ref_id !== null) {
            return false;
        }

        if ($fill !== []) {
            Lead::query()->whereKey($lead->id)->update($fill);
            $lead->forceFill($fill)->syncOriginal();
        }

        $linked = $lead->campaign_ref_id === null && $this->campaigns->linkLead($lead);

        return $fill !== [] || $linked;
    }

    /** A tenant's own field mapping for a provider, only when exactly one integration of it exists (otherwise which one is unknowable). */
    private array $mappings = [];

    private function mappingFor(string $provider): array
    {
        return $this->mappings[$provider] ??= (function () use ($provider) {
            $rows = Integration::query()->where('provider', $provider)->get();

            return $rows->count() === 1 ? (array) ($rows->first()->field_mapping ?? []) : [];
        })();
    }
}
