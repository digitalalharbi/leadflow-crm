<?php

namespace App\Domain\Campaigns;

use App\Domain\Tracking\PlatformCapabilities;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;

/**
 * Links leads to the campaign, ad set and ad that an ad-account sync has since brought in.
 *
 * A lead arrives carrying whatever ids its source gave it. The campaign table may not know them yet (the ad account
 * was not connected, or the sync had not reached that ad), so the lead sat with no row. When a sync later brings a
 * row whose platform id equals the id the lead already stores, the two are tied here.
 *
 * The only evidence used is an id the lead stored and a row the platform's own sync wrote. Nothing is created, an
 * existing link is never replaced, a name is filled only where the lead's own column is blank and only from the row
 * its id matched, and an ad whose campaign disagrees with the campaign the lead already has is reported as a conflict
 * and left alone. A second run over the same leads finds nothing to do. Always inside one tenant's context.
 */
class LeadRelinker
{
    /** Paid-platform leads that could still gain a link: they name an id and lack the row that id points at. */
    public function candidates()
    {
        return Lead::query()->reorder()->whereIn('platform', PlatformCapabilities::paidValues())->where(function ($q) {
            $q->where(fn ($w) => $w->whereNull('campaign_ref_id')->whereRaw("coalesce(campaign_id,'') <> ''"))
                ->orWhere(fn ($w) => $w->whereNull('ad_set_ref_id')->whereRaw("coalesce(adset_id,'') <> ''"))
                ->orWhere(fn ($w) => $w->whereNull('ad_ref_id')->whereRaw("coalesce(ad_id,'') <> ''"))
                // A lead that carries an ad id and no campaign at all can only be placed through the ad's own row.
                ->orWhere(fn ($w) => $w->whereNull('campaign_ref_id')->whereRaw("coalesce(ad_id,'') <> '' or coalesce(adset_id,'') <> ''"));
        });
    }

    /**
     * @return array{scanned:int, linked:int, campaigns:int, ad_sets:int, ads:int, conflicts:int}
     */
    public function run(int $limit = 2000): array
    {
        $totals = ['scanned' => 0, 'linked' => 0, 'campaigns' => 0, 'ad_sets' => 0, 'ads' => 0, 'conflicts' => 0];

        $this->candidates()->orderBy('id')->limit(max(1, $limit))->get()->each(function (Lead $lead) use (&$totals) {
            $totals['scanned']++;
            $result = $this->link($lead);

            if ($result === null) {
                $totals['conflicts']++;

                return;
            }

            foreach (['campaigns', 'ad_sets', 'ads'] as $key) {
                $totals[$key] += $result[$key];
            }

            $totals['linked'] += array_sum($result) > 0 ? 1 : 0;
        });

        return $totals;
    }

    /** @return array{campaigns:int, ad_sets:int, ads:int}|null null when the lead's ids point at rows that disagree */
    public function link(Lead $lead): ?array
    {
        $none = ['campaigns' => 0, 'ad_sets' => 0, 'ads' => 0];
        $platform = AdPlatform::fromLeadPlatform($lead->platform)?->value;

        if ($platform === null) {
            return $none;
        }

        $campaignExt = $this->clean($lead->campaign_id);
        $adSetExt = $this->clean($lead->adset_id);
        $adExt = $this->clean($lead->ad_id);

        $ad = $lead->ad_ref_id === null && $adExt !== null ? $this->row(Ad::query(), $platform, $adExt) : null;
        $adSet = $lead->ad_set_ref_id === null && $adSetExt !== null ? $this->row(AdSet::query(), $platform, $adSetExt) : null;
        $adSet ??= $ad?->ad_set_id !== null ? AdSet::query()->find($ad->ad_set_id) : null;

        $campaign = $lead->campaign_ref_id !== null
            ? Campaign::query()->find($lead->campaign_ref_id)
            : ($campaignExt !== null ? Campaign::query()->where('platform', $platform)->where('external_id', $campaignExt)->first() : null);

        $viaChild = $ad?->campaign_id ?? $adSet?->campaign_id;
        $campaign ??= $viaChild !== null ? Campaign::query()->find($viaChild) : null;

        if ($campaign === null) {
            return $none;
        }

        // Every row the lead's ids reached must belong to the one campaign; otherwise it is not ours to decide.
        foreach ([$ad?->campaign_id, $adSet?->campaign_id] as $parent) {
            if ($parent !== null && $parent !== $campaign->id) {
                return null;
            }
        }

        if ($campaign->platform !== $platform) {
            return null;
        }

        $refs = [];
        $fill = [];

        if ($lead->campaign_ref_id === null) {
            $refs['campaign_ref_id'] = $campaign->id;
        }

        if ($lead->ad_set_ref_id === null && $adSet !== null) {
            $refs['ad_set_ref_id'] = $adSet->id;
        }

        if ($lead->ad_ref_id === null && $ad !== null) {
            $refs['ad_ref_id'] = $ad->id;
        }

        $wanted = [
            'campaign_id' => $campaign->external_id, 'campaign_name' => $campaign->name,
            'adset_id' => $adSet?->external_id, 'adset_name' => $adSet?->name,
            'ad_id' => $ad?->external_id, 'ad_name' => $ad?->name,
        ];

        foreach ($wanted as $column => $value) {
            if (filled($value) && blank($lead->{$column}) && ($refs !== [])) {
                $fill[$column] = (string) $value;
            }
        }

        if ($refs === []) {
            return $none;
        }

        DB::transaction(function () use ($lead, $refs, $fill) {
            // A query-builder update: linking is bookkeeping and must not rescore the lead or write a timeline entry.
            Lead::query()->whereKey($lead->id)->update($refs + $fill);
            $lead->forceFill($refs + $fill)->syncOriginal();
        });

        return [
            'campaigns' => isset($refs['campaign_ref_id']) ? 1 : 0,
            'ad_sets' => isset($refs['ad_set_ref_id']) ? 1 : 0,
            'ads' => isset($refs['ad_ref_id']) ? 1 : 0,
        ];
    }

    /** The synced row carrying this platform id, whichever campaign of that platform it sits under. */
    private function row($query, string $platform, string $externalId)
    {
        return $query->where('external_id', $externalId)
            ->whereIn('campaign_id', Campaign::query()->where('platform', $platform)->select('id'))
            ->orderBy('id')->first();
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || $value === '—' ? null : $value;
    }
}
