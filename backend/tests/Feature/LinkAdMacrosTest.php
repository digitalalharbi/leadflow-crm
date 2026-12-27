<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Tracking\AdMacros;
use App\Domain\Tracking\Visitor;
use App\Enums\IntegrationProvider;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingLink;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The ad a customer came from, by the platform's own placeholders: the link carries them under fixed keys, the click keeps them, the
 * customer gets campaign, ad set and ad. A placeholder the platform left unreplaced, or one it does not offer, is absent: null, never "".
 *
 * Tenant isolation: test_another_workspace_neither_reads_the_template_nor_gets_the_ad.
 */
class LinkAdMacrosTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_platform_template_uses_its_documented_spelling_and_names_what_is_unconfirmed(): void
    {
        $meta = AdMacros::template('meta');
        $this->assertSame('mt_campaign_id={{campaign.id}}&mt_campaign_name={{campaign.name}}&mt_adset_id={{adset.id}}&mt_adset_name={{adset.name}}&mt_ad_id={{ad.id}}&mt_ad_name={{ad.name}}', $meta['params']);
        $this->assertSame([], $meta['unconfirmed']);

        $this->assertStringContainsString('mt_adset_id=__AID__', AdMacros::template('tiktok')['params']);
        $this->assertStringContainsString('mt_adset_id={{adSet.id}}', AdMacros::template('snapchat')['params']);
        $this->assertContains('ad_name', AdMacros::template('snapchat')['unconfirmed']);
        $this->assertSame('mt_campaign_id={campaignid}&mt_adset_id={adgroupid}&mt_ad_id={creative}', AdMacros::template('google')['params']);
        $this->assertSame(['campaign_name', 'adset_name', 'ad_name'], AdMacros::template('google')['unconfirmed']);
        $this->assertSame('api', AdMacros::template('linkedin')['kind']);
        $this->assertNull(AdMacros::template('linkedin')['params']);
        $this->assertNull(AdMacros::template('x')['params'], 'no macro is documented for X, so none is offered');
        $this->assertCount(6, AdMacros::template('x')['unconfirmed']);
        $this->assertNull(AdMacros::template('nope'));
    }

    public function test_unreplaced_placeholders_and_junk_are_dropped_and_real_values_kept(): void
    {
        $got = AdMacros::fromQuery([
            'mt_campaign_id' => ' 123 ', 'mt_campaign_name' => '{{campaign.name}}', 'mt_adset_id' => '__AID__', 'mt_adset_name' => '{adgroupid}',
            'mt_ad_id' => "78\n9", 'mt_ad_name' => str_repeat('x', 161), 'utm_source' => 'meta',
        ]);

        $this->assertSame(['campaign_id' => '123', 'ad_id' => '789'], $got);
    }

    private function link(array $t, Project $project, string $token): TrackingLink
    {
        return $this->asTenant($t['tenant'], fn () => TrackingLink::create([
            'token' => $token, 'name' => 'إعلان', 'channel' => 'meta', 'project_id' => $project->id, 'destination_url' => 'https://nargis.example/landing',
        ]));
    }

    private function lead(array $t, string $vid, string $token, string $phone): Lead
    {
        Event::fake([LeadCreated::class, LeadSignal::class]);
        $result = app(LeadIngestionService::class)->ingest($t['tenant'], IncomingLead::fromArray(IntegrationProvider::GenericWebhook, [
            'full_name' => 'عميل', 'phone' => $phone, 'visitor_id' => $vid, 'tracking_token' => $token,
        ]));

        return $this->asTenant($t['tenant'], fn () => Lead::findOrFail($result->lead->id));
    }

    public function test_the_ad_of_the_click_reaches_the_customer_and_an_unreplaced_one_stays_absent(): void
    {
        $t = $this->provisionTenant('Macro Co');
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $link = $this->link($t, $project, 'mac1234567');
        $plain = $this->link($t, $project, 'mac7654321');

        $vid = $this->get("/t/{$link->token}?mt_campaign_id=123&mt_adset_id=456&mt_ad_id=789&mt_ad_name=Ad%20One&mt_campaign_name=%7B%7Bcampaign.name%7D%7D")->assertRedirect()->getCookie(Visitor::COOKIE, false)->getValue();
        $lead = $this->lead($t, $vid, $link->token, '0551230101');

        $this->assertSame('123', $lead->campaign_id);
        $this->assertSame('456', $lead->adset_id);
        $this->assertSame('789', $lead->ad_id);
        $this->assertSame('Ad One', $lead->ad_name);
        $this->assertNull($lead->campaign_name, 'a placeholder the platform did not fill is absent, not text');
        $this->assertNull($lead->adset_name);

        $vid2 = $this->get("/t/{$plain->token}")->getCookie(Visitor::COOKIE, false)->getValue();
        $other = $this->lead($t, $vid2, $plain->token, '0551230102');
        $this->assertNull($other->ad_id);
        $this->assertNull($other->campaign_id);
    }

    public function test_another_workspace_neither_reads_the_template_nor_gets_the_ad(): void
    {
        $a = $this->provisionTenant('Macro A');
        $b = $this->provisionTenant('Macro B');
        $project = $this->asTenant($a['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $link = $this->link($a, $project, 'mac9999999');

        $this->actingAs($a['admin'])->getJson("/api/v1/tracking/links/{$link->uuid}/macros")->assertOk()
            ->assertJsonPath('data.platforms.0.platform', 'meta')
            ->assertJsonPath('data.platforms.0.ad_url', $link->url().'?'.AdMacros::template('meta')['params']);
        $this->actingAs($b['admin'])->getJson("/api/v1/tracking/links/{$link->uuid}/macros")->assertNotFound();

        $vid = $this->get("/t/{$link->token}?mt_ad_id=555")->getCookie(Visitor::COOKIE, false)->getValue();
        $rivalLead = $this->lead($b, $vid, $link->token, '0551230103');
        $this->assertNull($rivalLead->ad_id, "another workspace's visitor and link never lend their ad");
    }

    public function test_every_unconfirmed_macro_is_offered_as_unconfirmed_and_each_platform_link_lands_with_its_own_utm(): void
    {
        $t = $this->provisionTenant('Macro UTM Co');
        $this->actingAs($t['admin'])->postJson('/api/v1/tracking/approved-hosts', ['host' => 'site.example'])->assertCreated();
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'مشروع']));

        foreach (['meta' => 'facebook', 'tiktok' => 'tiktok', 'snapchat' => 'snapchat', 'google' => 'google', 'linkedin' => 'linkedin', 'x' => 'x'] as $platform => $source) {
            $made = $this->actingAs($t['admin'])->postJson('/api/v1/tracking/links', [
                'name' => "إعلان {$platform}", 'channel' => $platform, 'project_id' => $project->uuid, 'destination_url' => 'https://site.example/p',
                'utm_source' => $source, 'utm_medium' => 'paid', 'utm_campaign' => 'dec',
            ])->assertCreated();

            $location = (string) $this->get('/t/'.$made->json('data.link.token'))->assertRedirect()->headers->get('Location');
            parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
            $this->assertSame([$source, 'paid', 'dec'], [$q['utm_source'] ?? null, $q['utm_medium'] ?? null, $q['utm_campaign'] ?? null], "{$platform}: the landing carries the link's own UTM");

            $row = collect($this->actingAs($t['admin'])->getJson('/api/v1/tracking/links/'.$made->json('data.link.id').'/macros')->assertOk()->json('data.platforms'))->firstWhere('platform', $platform);
            $this->assertSame(AdMacros::template($platform)['unconfirmed'], $row['unconfirmed'], "{$platform}: what is unconfirmed is sent to the screen to be marked");
        }
    }
}
