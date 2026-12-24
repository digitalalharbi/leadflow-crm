<?php

namespace App\Domain\Tracking;

use App\Models\Lead;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;

/**
 * Why paid leads have no campaign, read from the evidence each one stored, so the answer to "why are there so many
 * with no campaign" is a count per cause and per source instead of a guess.
 *
 * It reads and counts; it never writes, and it names no person: only counts, source names and the NAMES of the fields a
 * payload carried (never a value). The causes, in the order they are decided:
 *
 *   fixable_payload    the lead's own stored payload or earlier arrival names it: the repair centre can fill it now
 *   fixable_structure  it names an ad or ad set whose campaign the platform's structure (synced) holds: fixable now
 *   ids_not_synced     it names an ad or ad set, and nothing we hold says which campaign (sync the account to resolve it)
 *   partial_names      only a name of an ad set or ad, no id and no campaign: nothing safe to match on
 *   no_attribution_keys  the payload carries nothing about a campaign, ad set or ad: the source never sent it
 *   empty_payload      nothing was stored with the lead (typed in, or imported without the row)
 *
 * A lead whose cause is not "fixable" stays unknown. Nothing here guesses a campaign from a platform's name or from a
 * neighbouring lead.
 */
class AttributionGaps
{
    public const REASONS = ['fixable_payload', 'fixable_structure', 'ids_not_synced', 'partial_names', 'no_attribution_keys', 'empty_payload'];

    /** Leads classified per call: the evidence read costs a few queries each, so the figure is a sample with the total beside it. */
    public const SAMPLE = 200;

    private const KEY_IGNORE = ['phone', 'phone_number', 'mobile', 'email', 'full_name', 'name', 'first_name', 'last_name', 'city', 'lead_id', 'id', 'created_at', 'create_time', 'created_time'];

    public function __construct(private AttributionBackfill $backfill) {}

    /**
     * @param  string|null  $platform  a source key of PlatformCapabilities::PAID, or null for all paid platforms
     * @return array<string,mixed>
     */
    public function report(?string $platform): array
    {
        $tenant = (int) app(TenantContext::class)->id();

        return Cache::remember("attribution-gaps:{$tenant}:".($platform ?? 'all'), 120, fn () => $this->build($platform));
    }

    /** @return array<string,mixed> */
    private function build(?string $platform): array
    {
        $values = $platform !== null ? PlatformCapabilities::valuesOf($platform) : PlatformCapabilities::paidValues();
        $gap = fn () => Lead::query()->reorder()->whereIn('platform', $values)->whereRaw("coalesce(campaign_id,'') = '' and coalesce(campaign_name,'') = ''");

        $total = (clone $gap())->count();
        $byProvider = $gap()->selectRaw('provider, count(*) as n')->groupBy('provider')->orderByDesc('n')->toBase()->get()
            ->mapWithKeys(fn ($r) => [(string) $r->provider => (int) $r->n])->all();
        $byPlatform = [];

        foreach (PlatformCapabilities::PAID as $source) {
            $n = Lead::query()->reorder()->whereIn('platform', PlatformCapabilities::valuesOf($source))->whereRaw("coalesce(campaign_id,'') = '' and coalesce(campaign_name,'') = ''")->count();
            $n > 0 && $byPlatform[$source] = $n;
        }

        $counts = array_fill_keys(self::REASONS, 0);
        $perProvider = [];
        $keys = [];

        foreach ($gap()->latest('id')->limit(self::SAMPLE)->get() as $lead) {
            $reason = $this->classify($lead);
            $counts[$reason]++;
            $perProvider[(string) $lead->provider][$reason] = ($perProvider[(string) $lead->provider][$reason] ?? 0) + 1;

            if (in_array($reason, ['no_attribution_keys', 'partial_names'], true)) {
                foreach (array_keys(array_filter((array) $lead->provider_payload, 'is_scalar')) as $k) {
                    $k = mb_substr((string) $k, 0, 60);
                    ! in_array(AttributionKeys::fold($k), self::KEY_IGNORE, true) && $keys[$k] = ($keys[$k] ?? 0) + 1;
                }
            }
        }

        arsort($keys);
        $sampled = array_sum($counts);

        return [
            'platform' => $platform,
            'total' => $total,
            'sampled' => $sampled,
            'by_platform' => $byPlatform,
            'by_provider' => $byProvider,
            'reasons' => array_map(fn (string $r) => ['reason' => $r, 'count' => $counts[$r], 'action' => $this->action($r)], self::REASONS),
            'reasons_by_provider' => $perProvider,
            // What the sources that carried nothing DID send, by field name only, so the person can see what to add to the feed.
            'payload_keys' => array_map(fn ($k, $n) => ['key' => (string) $k, 'count' => $n], array_slice(array_keys($keys), 0, 15), array_slice(array_values($keys), 0, 15)),
        ];
    }

    private function classify(Lead $lead): string
    {
        $evidence = $this->backfill->evidence($lead);
        $fill = $evidence['fill'];

        // Only a campaign counts as "fixable": an ad id alone, filled into its own column, still leaves the lead with no campaign.
        if (isset($fill['campaign_id']) || isset($fill['campaign_name'])) {
            return $evidence['from'] === 'structure' ? 'fixable_structure' : 'fixable_payload';
        }

        if ((array) $lead->provider_payload === [] && $fill === []) {
            return 'empty_payload';
        }

        if (filled($lead->ad_id) || filled($lead->adset_id) || isset($fill['ad_id']) || isset($fill['adset_id'])) {
            return 'ids_not_synced';
        }

        if (filled($lead->ad_name) || filled($lead->adset_name) || isset($fill['ad_name']) || isset($fill['adset_name'])) {
            return 'partial_names';
        }

        return 'no_attribution_keys';
    }

    /** The one thing to do about each cause: the screen draws the matching action. */
    private function action(string $reason): string
    {
        return match ($reason) {
            'fixable_payload', 'fixable_structure' => 'repair',
            'ids_not_synced' => 'sync_account',
            'partial_names', 'no_attribution_keys' => 'fix_feed',
            default => 'create_link',
        };
    }
}
