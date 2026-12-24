<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Why paid leads have no campaign, counted by cause and by source, and the one cause a machine can settle from the
 * platform's own structure: an ad or ad set id that belongs to exactly one campaign. Fake rows only.
 */
class AttributionGapsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Gaps A');
        $this->b = $this->provisionTenant('Gaps B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($attributes + ['full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'platform' => 'snapchat', 'provider' => 'google_sheets']));
    }

    private function structure(array $t, string $platform = 'snapchat', string $campaignExternal = 'c1', string $ad = 'a1'): Campaign
    {
        return $this->asTenant($t['tenant'], function () use ($platform, $campaignExternal, $ad) {
            $campaign = Campaign::create(['platform' => $platform, 'external_id' => $campaignExternal, 'name' => 'حملة الشتاء', 'origin' => Campaign::ORIGIN_SYNC]);
            $set = AdSet::create(['campaign_id' => $campaign->id, 'external_id' => 's1', 'name' => 'مجموعة 1']);
            Ad::create(['campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'external_id' => $ad, 'name' => 'إعلان 1']);

            return $campaign;
        });
    }

    private function report(array $t, string $platform = 'snapchat'): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/data-quality/attribution-gaps?platform='.$platform)->assertOk()->json('data');
    }

    private function reasons(array $report): array
    {
        return collect($report['reasons'])->pluck('count', 'reason')->all();
    }

    public function test_each_lead_without_a_campaign_is_counted_under_the_cause_its_own_evidence_gives(): void
    {
        $this->structure($this->a);
        $this->lead($this->a, ['provider_payload' => ['ad_id' => 'a1']]);                         // the structure knows this ad
        $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'مكتوبة']]);              // its payload names it
        $this->lead($this->a, ['provider_payload' => ['ad_id' => 'unknown-ad']]);                 // an id nothing holds
        $this->lead($this->a, ['provider_payload' => ['ad_name' => 'إعلان بلا رقم']]);             // a name alone
        $this->lead($this->a, ['provider_payload' => ['notes' => 'x', 'phone' => '0551234567']]);  // nothing about a campaign
        $this->lead($this->a);                                                                      // nothing stored at all

        $r = $this->report($this->a);

        $this->assertSame(6, $r['total']);
        $this->assertSame(['fixable_payload' => 1, 'fixable_structure' => 1, 'ids_not_synced' => 1, 'partial_names' => 1, 'no_attribution_keys' => 1, 'empty_payload' => 1], $this->reasons($r));
        $this->assertSame(['google_sheets' => 6], $r['by_provider']);
        $this->assertSame(['snapchat' => 6], $r['by_platform']);
    }

    public function test_the_payload_field_names_a_feed_did_send_are_listed_without_any_value_or_contact_field(): void
    {
        $this->lead($this->a, ['provider_payload' => ['notes' => 'سر الراتب 99999', 'source_tab' => 'x', 'phone' => '0551234567', 'email' => 'a@b.test']]);

        $r = $this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality/attribution-gaps?platform=snapchat')->assertOk();
        $keys = array_column($r->json('data.payload_keys'), 'key');

        $this->assertEqualsCanonicalizing(['notes', 'source_tab'], $keys);
        $this->assertStringNotContainsString('99999', $r->getContent());
        $this->assertStringNotContainsString('a@b.test', $r->getContent());
    }

    public function test_an_ad_id_fills_its_campaign_through_the_repair_centre_and_can_be_undone(): void
    {
        $this->structure($this->a);
        $lead = $this->lead($this->a, ['provider_payload' => ['ad_id' => 'a1']]);

        $preview = $this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality/repairs/attribution')->assertOk()->json('data.items');
        $item = collect($preview)->firstWhere('key', $lead->uuid);
        $this->assertSame('structure', $item['evidence']);
        $this->assertContains('campaign_id', array_column($item['changes'], 'field'));
        $this->assertNull($lead->fresh()->campaign_id, 'a preview writes nothing');

        $this->actingAs($this->a['admin'])->postJson('/api/v1/data-quality/repairs/attribution/apply', ['keys' => [$lead->uuid]])->assertOk();
        $lead = $lead->fresh();
        $this->assertSame('c1', $lead->campaign_id);
        $this->assertSame('حملة الشتاء', $lead->campaign_name);
        $this->assertNotNull($lead->campaign_ref_id);

        $repair = $this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality/repairs/applied')->json('data.0.id');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$repair}/undo")->assertOk();
        $this->assertNull($lead->fresh()->campaign_id);
    }

    public function test_an_ad_set_id_resolves_when_the_lead_has_no_ad_and_two_campaigns_claiming_one_id_resolve_nothing(): void
    {
        $this->structure($this->a);
        $bySet = $this->lead($this->a, ['provider_payload' => ['ad_squad_id' => 's1']]);
        $this->assertSame('fixable_structure', collect($this->report($this->a)['reasons'])->firstWhere('count', 1)['reason']);

        // A second campaign holding the same ad set id: ambiguous, so the lead is left alone.
        $this->asTenant($this->a['tenant'], function () {
            $other = Campaign::create(['platform' => 'snapchat', 'external_id' => 'c2', 'name' => 'أخرى', 'origin' => Campaign::ORIGIN_SYNC]);
            AdSet::create(['campaign_id' => $other->id, 'external_id' => 's1', 'name' => 'مكررة']);
        });
        Cache::flush();

        $this->assertSame(0, $this->reasons($this->report($this->a))['fixable_structure']);
        $this->assertSame(1, $this->reasons($this->report($this->a))['ids_not_synced']);
        $this->assertNull($bySet->fresh()->campaign_id);
    }

    public function test_another_platforms_ad_with_the_same_id_is_never_used(): void
    {
        $this->structure($this->a, 'meta', 'm-c1', 'a1');
        $this->lead($this->a, ['provider_payload' => ['ad_id' => 'a1']]);

        $this->assertSame(0, $this->reasons($this->report($this->a))['fixable_structure']);
        $this->assertSame(1, $this->reasons($this->report($this->a))['ids_not_synced']);
    }

    public function test_one_company_neither_counts_nor_resolves_with_another_companys_rows(): void
    {
        $this->structure($this->a);
        $this->lead($this->a, ['provider_payload' => ['ad_id' => 'a1']]);
        $theirs = $this->lead($this->b, ['provider_payload' => ['ad_id' => 'a1']]);

        $mine = $this->report($this->a);
        $other = $this->report($this->b);

        $this->assertSame(1, $mine['total']);
        $this->assertSame(1, $other['total']);
        $this->assertSame(0, $this->reasons($other)['fixable_structure'], "B holds none of A's structure");
        $this->assertSame(1, $this->reasons($other)['ids_not_synced']);
        $this->assertNull($theirs->fresh()->campaign_id);
    }

    public function test_an_unknown_platform_is_refused_and_a_person_who_may_not_read_leads_gets_nothing(): void
    {
        $this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality/attribution-gaps?platform=nope')->assertUnprocessable();
        $this->actingAs($this->makeUser($this->a['tenant'], Role::Sales))->getJson('/api/v1/data-quality/attribution-gaps')->assertForbidden();
    }
}
