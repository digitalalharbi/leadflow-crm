<?php

namespace App\Domain\Tracking;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Campaigns\AdPlatform;
use App\Domain\Campaigns\CampaignResolver;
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
    private const COLUMNS = ['campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'click_id'];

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

        return ['fill' => $fill, 'from' => $from];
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
