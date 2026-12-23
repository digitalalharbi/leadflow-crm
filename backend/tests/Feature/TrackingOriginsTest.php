<?php

namespace Tests\Feature;

use App\Domain\Tracking\PlatformCapabilities;
use App\Enums\IntegrationProvider;
use App\Models\AdConnection;
use App\Models\Lead;
use App\Models\TrackingLink;
use App\Services\Integrations\ProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Without a tracking link" is not "broken": a lead is a defect only when a paid platform supplied nothing about its
 * campaign. Organic visits and chats nobody could trace are counted, and never blamed.
 */
class TrackingOriginsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Origins Co');
    }

    private function lead(string $platform, array $attributes = [], ?array $tenant = null): Lead
    {
        return $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'platform' => $platform] + $attributes));
    }

    private function origins(?array $tenant = null, array $query = []): array
    {
        return $this->actingAs(($tenant ?? $this->t)['admin'])->getJson('/api/v1/tracking/origins?'.http_build_query($query))->assertOk()->json('data');
    }

    public function test_each_lead_lands_in_exactly_one_honest_class(): void
    {
        $link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create(['token' => 'tokorig123', 'name' => 'ل', 'channel' => 'snapchat']));
        $tracked = $this->lead('snapchat');
        $this->asTenant($this->t['tenant'], fn () => $tracked->forceFill(['first_touch_link_id' => $link->id])->saveQuietly());
        $this->lead('meta', ['campaign_id' => 'c-1', 'ad_id' => 'a-1', 'provider' => 'meta']);       // named by the platform
        $this->lead('meta', ['provider_payload' => ['is_organic' => true]]);                          // Meta says organic
        $this->lead('website');                                                                        // our own page, no link
        $this->lead('whatsapp');                                                                       // a chat
        $this->lead('manual');                                                                         // typed in
        $this->lead('snapchat', ['provider' => 'google_sheets']);                                      // paid, nothing

        $data = $this->origins();

        $this->assertSame(7, $data['total']);
        $this->assertSame(['tracked' => 1, 'campaign' => 1, 'organic' => 2, 'untraceable' => 2, 'paid_missing' => 1], $data['classes']);
        $this->assertSame(4, $data['paid']['leads'], 'snapchat x2 and meta x2; the unpaid sources are not in it');
    }

    public function test_only_a_paid_lead_with_nothing_is_a_gap_and_untraceable_ones_are_never_counted(): void
    {
        foreach (range(1, 6) as $i) {
            $this->lead('whatsapp');
            $this->lead('manual');
        }
        $this->lead('meta', ['campaign_name' => 'حملة']);

        $data = $this->origins();

        $this->assertSame(0, $data['paid']['missing']);
        $this->assertEquals(0.0, $data['paid']['percent']);
        $this->assertNull(collect($data['platforms'])->firstWhere('platform', 'whatsapp')['missing_percent']);
        $this->assertNull(collect($data['platforms'])->firstWhere('platform', 'whatsapp')['action']);
    }

    public function test_the_one_action_depends_on_whether_the_platforms_own_pipe_should_have_carried_it(): void
    {
        $this->lead('meta', ['provider' => 'meta']);                  // Meta's API gives campaign ids: reconnect
        $this->lead('snapchat', ['provider' => 'generic_webhook']);   // nothing promised: make a link per ad

        $platforms = collect($this->origins()['platforms'])->keyBy('platform');

        $this->assertSame('reconnect', $platforms['meta']['action']);
        $this->assertSame('create_link', $platforms['snapchat']['action']);
        $this->assertSame(['campaign', 'adset', 'ad'], $platforms['meta']['lacks']);
    }

    public function test_the_health_board_no_longer_blames_whatsapp_or_a_quiet_connected_platform(): void
    {
        foreach (range(1, 4) as $i) {
            $this->lead('whatsapp');
        }

        $health = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/health?days=7')->assertOk()->json('data');
        $wa = collect($health['platforms'])->firstWhere('platform', 'whatsapp');

        $this->assertSame(0, $wa['unattributed']);
        $this->assertNull($wa['unattributed_percent']);
        $this->assertNotContains('paid_unlinked', array_column($health['recommendations'], 'key'));
    }

    public function test_a_linked_platform_that_never_delivered_is_waiting_not_at_risk(): void
    {
        $this->asTenant($this->t['tenant'], fn () => AdConnection::create(['platform' => 'tiktok', 'credentials' => ['access_token' => 'tok', 'pixel_id' => '123'], 'is_active' => true]));

        $health = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/health?days=7')->assertOk()->json('data');
        $row = collect($health['platforms'])->firstWhere('platform', 'tiktok');

        $this->assertTrue($row['connected']);
        // Nothing ever arrived and nothing refused us: there is no evidence of a fault, only of a first lead still to come.
        $this->assertSame('idle', $row['status']);
        $this->assertSame(0, $health['summary']['at_risk']);
    }

    public function test_a_paid_gap_is_said_once_per_platform_with_its_action(): void
    {
        foreach (range(1, 3) as $i) {
            $this->lead('snapchat', ['provider' => 'generic_webhook']);
        }

        $health = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/health?days=7')->assertOk()->json('data');
        $rec = collect($health['recommendations'])->firstWhere('key', 'paid_unlinked');

        $this->assertNotNull($rec);
        $this->assertSame('snapchat', $rec['platform']);
        $this->assertSame('links', $rec['to']);
    }

    public function test_one_workspace_never_sees_another_workspaces_origins(): void
    {
        $other = $this->provisionTenant('Other Co');
        foreach (range(1, 5) as $i) {
            $this->lead('snapchat', ['provider' => 'generic_webhook'], $other);
        }
        $this->lead('meta', ['campaign_name' => 'x']);

        $mine = $this->origins();
        $theirs = $this->origins($other);

        $this->assertSame(1, $mine['total']);
        $this->assertSame(0, $mine['paid']['missing']);
        $this->assertSame(5, $theirs['total']);
        $this->assertSame(5, $theirs['paid']['missing']);
    }

    public function test_the_capability_matrix_never_promises_what_a_platform_lacks(): void
    {
        $data = $this->origins();

        $this->assertSame('no', $data['capabilities']['meta']['utm'], 'an instant form carries no UTM');
        $this->assertSame('no', $data['capabilities']['meta']['click_id']);
        $this->assertSame('no', $data['capabilities']['whatsapp']['utm']);
        $this->assertSame('yes', $data['capabilities']['landing_page']['utm']);
        $this->assertSame(PlatformCapabilities::FIELDS, $data['fields']);
    }

    public function test_provider_payloads_keep_campaign_ad_set_ad_form_and_lead_id_under_each_platforms_names(): void
    {
        $registry = app(ProviderRegistry::class);

        $meta = $registry->get(IntegrationProvider::Meta->value)->toIncomingLead([
            'id' => '555', 'platform' => 'ig', 'campaign_id' => 'c1', 'campaign_name' => 'حملة', 'adset_id' => 's1', 'adset_name' => 'مجموعة',
            'ad_id' => 'a1', 'ad_name' => 'إعلان', 'form_id' => 'f1', 'field_data' => [['name' => 'full_name', 'values' => ['سعد']], ['name' => 'phone_number', 'values' => ['0551234567']]],
        ]);

        $this->assertSame('instagram', $meta->platform);
        $this->assertSame(['c1', 's1', 'a1', 'f1', '555'], [$meta->campaignId, $meta->adsetId, $meta->adId, $meta->formId, $meta->providerLeadId]);

        $snap = $registry->get(IntegrationProvider::Snapchat->value)->toIncomingLead(['lead_id' => 'L9', 'campaign_id' => 'sc1', 'ad_squad_id' => 'sq1', 'ad_squad_name' => 'فريق', 'ad_id' => 'sa1', 'phone' => '0551234567']);
        $this->assertSame(['sq1', 'فريق', 'L9'], [$snap->adsetId, $snap->adsetName, $snap->providerLeadId]);

        $tiktok = $registry->get(IntegrationProvider::TikTok->value)->toIncomingLead(['campaign_id' => 'tt1', 'adgroup_id' => 'g1', 'adgroup_name' => 'مجموعة', 'ad_id' => 'ta1', 'phone' => '0551234567', 'utm_medium' => 'paid']);
        $this->assertSame(['g1', 'مجموعة', 'paid'], [$tiktok->adsetId, $tiktok->adsetName, $tiktok->utmMedium]);
        $this->assertNull($tiktok->source, 'a UTM medium is not the source');
    }
}
