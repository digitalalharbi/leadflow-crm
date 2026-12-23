<?php

namespace Tests\Feature;

use App\Domain\Tracking\AttributionKeys;
use App\Domain\Tracking\LeadOrigins;
use App\Enums\IntegrationProvider;
use App\Models\Campaign;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Services\Integrations\LeadPuller;
use App\Services\Integrations\ProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Campaign and ad ids lost to a spelling, and the way back: key folding at the door, a pull that corrects a lead on the
 * next poll, and a dry-run-first backfill from stored payloads. Fake payloads only; no platform is contacted.
 */
class AttributionBackfillTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Attr A');
        $this->b = $this->provisionTenant('Attr B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($attributes + ['full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'platform' => 'snapchat', 'provider' => 'snapchat']));
    }

    public function test_keys_are_folded_so_every_spelling_reaches_its_field(): void
    {
        $found = AttributionKeys::extract([
            'Campaign Name' => 'حملة الشتاء', 'campaignId' => 'c-9', 'Ad-Squad-Name' => 'مجموعة', 'lead' => ['ad_squad_id' => 's-3', 'Creative ID' => 'a-7'],
            'Lead Form ID' => 'f-1', 'ScCid' => 'abc',
        ]);

        $this->assertSame('حملة الشتاء', $found['campaign_name']);
        $this->assertSame('c-9', $found['campaign_id']);
        $this->assertSame('مجموعة', $found['adset_name']);
        $this->assertSame('s-3', $found['adset_id']);
        $this->assertSame('a-7', $found['ad_id']);
        $this->assertSame('f-1', $found['form_id']);
        $this->assertSame('abc', $found['click_id']);
        $this->assertSame([], AttributionKeys::extract(['notes' => 'x', 'city' => 'الرياض']), 'nothing is invented from unrelated keys');
    }

    public function test_the_snapchat_provider_keeps_a_campaign_written_with_spaces_and_camel_case(): void
    {
        $incoming = app(ProviderRegistry::class)->get(IntegrationProvider::Snapchat)->toIncomingLead([
            'Full Name' => 'سعد', 'phone_number' => '0551112222', 'Campaign Name' => 'حملة', 'adSquadId' => 'sq-1', 'Ad Name' => 'إعلان',
        ]);

        $this->assertSame('حملة', $incoming->campaignName);
        $this->assertSame('sq-1', $incoming->adsetId);
        $this->assertSame('إعلان', $incoming->adName);
    }

    public function test_a_pull_that_meets_a_row_again_gives_its_lead_the_campaign_it_now_names(): void
    {
        $integration = $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'acc'],
        ]));
        $row = ['lead_id' => 'L-1', 'full_name' => 'نورة', 'phone_number' => '0553332222'];

        // The row was taken on an earlier poll, before its source named a campaign.
        $lead = $this->lead($this->a, ['provider_lead_id' => 'L-1', 'full_name' => 'نورة', 'phone_normalized' => '+966553332222']);
        $this->asTenant($this->a['tenant'], fn () => LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'tiktok', 'platform' => 'tiktok', 'provider_lead_id' => 'L-1', 'was_duplicate' => false, 'received_at' => now()]));
        $this->assertNull($lead->campaign_ref_id);

        // Snapchat no longer pulls (its leads arrive by signed webhook), so the re-pull is shown on TikTok, which does.
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => [$row + ['Campaign Name' => 'حملة الشتاء', 'campaign_id' => 'c-1', 'ad_squad_id' => 's-1']]]])]);
        $result = $this->asTenant($this->a['tenant'], fn () => app(LeadPuller::class)->pull($this->a['tenant'], $integration));

        $this->assertSame(1, $result['skipped']);
        $lead = $lead->fresh();
        $this->assertSame('c-1', $lead->campaign_id);
        $this->assertSame('s-1', $lead->adset_id);
        $this->assertNotNull($lead->campaign_ref_id);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => Lead::query()->count()), 'no second lead');
    }

    public function test_the_backfill_is_a_dry_run_until_told_otherwise_then_fills_links_and_is_idempotent(): void
    {
        $lead = $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'حملة', 'ad_squad_id' => 's-5', 'Ad ID' => 'a-5']]);
        $manual = $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'الجديدة'], 'campaign_name' => 'بقلم المسؤول']);

        $this->artisan('leadflow:backfill-attribution', ['--tenant' => $this->a['tenant']->slug])->assertSuccessful();
        $this->assertNull($lead->fresh()->campaign_name, 'dry run wrote nothing');
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => Campaign::query()->count()));

        $this->artisan('leadflow:backfill-attribution', ['--tenant' => $this->a['tenant']->slug, '--apply' => true])->assertSuccessful();

        $lead = $lead->fresh();
        $this->assertSame('حملة', $lead->campaign_name);
        $this->assertSame('s-5', $lead->adset_id);
        $this->assertSame('a-5', $lead->ad_id);
        $this->assertNotNull($lead->campaign_ref_id);
        $this->assertSame('بقلم المسؤول', $manual->fresh()->campaign_name, 'a value already there is never overwritten');

        $campaigns = $this->asTenant($this->a['tenant'], fn () => Campaign::query()->count());
        $this->artisan('leadflow:backfill-attribution', ['--tenant' => $this->a['tenant']->slug, '--apply' => true])->assertSuccessful();
        $this->assertSame($campaigns, $this->asTenant($this->a['tenant'], fn () => Campaign::query()->count()), 'a second run changes nothing');
    }

    public function test_one_tenants_backfill_never_touches_another_tenants_leads(): void
    {
        $mine = $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'حملة أ']]);
        $theirs = $this->lead($this->b, ['provider_payload' => ['Campaign Name' => 'حملة ب']]);

        $this->artisan('leadflow:backfill-attribution', ['--tenant' => $this->a['tenant']->slug, '--apply' => true])->assertSuccessful();

        $this->assertSame('حملة أ', $mine->fresh()->campaign_name);
        $this->assertNull($theirs->fresh()->campaign_name);
        $this->assertNull($theirs->fresh()->campaign_ref_id);
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => Campaign::query()->count()));
    }

    public function test_a_lead_with_nothing_stored_stays_a_gap_and_organic_or_unknown_ones_are_never_an_error(): void
    {
        $this->lead($this->a);                                                       // paid, nothing stored: honest gap
        $this->lead($this->a, ['platform' => 'website', 'provider' => 'webhook']);   // organic
        $this->lead($this->a, ['platform' => 'manual', 'provider' => 'manual']);     // unknown

        $this->artisan('leadflow:backfill-attribution', ['--tenant' => $this->a['tenant']->slug, '--apply' => true])->assertSuccessful();

        $origins = $this->asTenant($this->a['tenant'], fn () => (new LeadOrigins)->build(now()->subDay(), now()->addDay()));
        $this->assertSame(1, $origins['classes']['paid_missing'], 'nothing was made up');
        $this->assertSame(1, $origins['classes']['organic']);
        $this->assertSame(1, $origins['classes']['untraceable']);
        $this->assertSame(1, $origins['paid']['leads'], 'organic and unknown leads are not in the paid denominator');
    }
}
