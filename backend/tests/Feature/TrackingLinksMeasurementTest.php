<?php

namespace Tests\Feature;

use App\Domain\Tracking\TestToken;
use App\Domain\Tracking\Visitor;
use App\Enums\Role;
use App\Models\Project;
use App\Models\TrackingApprovedHost;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Models\TrackingLinkRevision;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lane D, the measurement engine: what a click is, what is not one, where a link may send people, and the edit log.
 * The acceptance case of the spec lives here too: ten taps on a Snapchat link and five on a TikTok link are fifteen
 * taps — never fifteen messages.
 */
class TrackingLinksMeasurementTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605 Version/17 Mobile Safari/604';

    private array $t;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Links Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس']));
        $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/approved-hosts', ['host' => 'nargis.example'])->assertCreated();
    }

    private function make(array $extra = [], $as = null): array
    {
        return ($as ?? $this->actingAs($this->t['admin']))->postJson('/api/v1/tracking/links', $extra + [
            'name' => 'رابط', 'channel' => 'snapchat', 'project_id' => $this->project->uuid,
            'destination_type' => 'web', 'destination_url' => 'https://nargis.example/p',
        ])->assertCreated()->json('data.link');
    }

    private function tap(string $token, array $headers = [], string $query = '')
    {
        return $this->withHeaders($headers + ['User-Agent' => self::PHONE_UA])->get("/t/{$token}{$query}");
    }

    private function counts(string $token): array
    {
        return $this->asTenant($this->t['tenant'], function () use ($token) {
            $id = TrackingLink::where('token', $token)->value('id');

            return TrackingEvent::where('tracking_link_id', $id)->get()->countBy('event_type')->all();
        });
    }

    // ------------------------------------------------------------ acceptance

    public function test_ten_taps_on_snapchat_and_five_on_tiktok_are_fifteen_taps_and_no_messages(): void
    {
        $snap = $this->make(['name' => 'سناب', 'channel' => 'snapchat']);
        $tik = $this->make(['name' => 'تيك توك', 'channel' => 'tiktok']);

        for ($i = 0; $i < 10; $i++) {
            $this->tap($snap['token'])->assertRedirect();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->tap($tik['token'])->assertRedirect();
        }

        $this->assertSame(10, $this->counts($snap['token'])['click']);
        $this->assertSame(5, $this->counts($tik['token'])['click']);
        // The redirect is its own stage, one per counted tap.
        $this->assertSame(10, $this->counts($snap['token'])['redirect']);

        $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/links')->assertOk();
        $byToken = collect($list->json('data.links'))->keyBy('token');
        $this->assertSame(10, $byToken[$snap['token']]['stats']['clicks']);
        $this->assertSame(5, $byToken[$tik['token']]['stats']['clicks']);
    }

    // ------------------------------------------------------------ what is not a click

    public function test_robots_previews_and_prefetches_are_sent_on_but_not_counted(): void
    {
        $link = $this->make();

        foreach ([
            ['User-Agent' => 'WhatsApp/2.23.20 A'], ['User-Agent' => 'facebookexternalhit/1.1'], ['User-Agent' => 'Googlebot/2.1'],
            ['User-Agent' => 'python-requests/2.31'], ['User-Agent' => ''], ['Sec-Purpose' => 'prefetch;prerender'], ['Purpose' => 'prefetch'],
        ] as $headers) {
            $this->withHeaders($headers + ['User-Agent' => self::PHONE_UA])->get("/t/{$link['token']}")->assertRedirect();
        }

        $this->assertArrayNotHasKey('click', $this->counts($link['token']));
        $this->assertArrayNotHasKey('redirect', $this->counts($link['token']));
        $this->assertGreaterThanOrEqual(1, $this->counts($link['token'])['filtered_click']);

        $stats = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/links')->json('data.links.0.stats');
        $this->assertSame(0, $stats['clicks']);
        $this->assertSame(0, $stats['visitors']);
        $this->assertArrayHasKey('bot', $stats['filtered']);
    }

    public function test_a_phone_app_browser_is_a_person_not_a_robot(): void
    {
        $link = $this->make();

        foreach (['Mozilla/5.0 (iPhone) Instagram 300.0 (iPhone14,2)', 'Mozilla/5.0 (Linux; Android 13) Snapchat/12.0', 'Mozilla/5.0 (Linux; Android 13) trill_2023 musical_ly_2023'] as $ua) {
            $this->withHeaders(['User-Agent' => $ua])->get("/t/{$link['token']}")->assertRedirect();
        }

        $this->assertSame(3, $this->counts($link['token'])['click']);
    }

    public function test_a_double_tap_is_one_click_and_a_return_later_is_another(): void
    {
        $link = $this->make();
        $vid = $this->tap($link['token'])->getCookie(Visitor::COOKIE, false)->getValue();

        $this->withUnencryptedCookie(Visitor::COOKIE, $vid)->withHeaders(['User-Agent' => self::PHONE_UA])->get("/t/{$link['token']}")->assertRedirect();

        $this->assertSame(1, $this->counts($link['token'])['click']);
        $this->assertSame(1, $this->counts($link['token'])['filtered_click']);

        $this->travel(30)->seconds();
        $this->withUnencryptedCookie(Visitor::COOKIE, $vid)->withHeaders(['User-Agent' => self::PHONE_UA])->get("/t/{$link['token']}")->assertRedirect();

        $this->assertSame(2, $this->counts($link['token'])['click']);

        // Two taps, one browser: clicks 2, estimated visitors 1 — and the method says it is an estimate.
        $stats = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/links/{$link['id']}/analytics")->assertOk();
        $this->assertSame(2, $stats->json('data.analytics.counts.clicks'));
        $this->assertSame(1, $stats->json('data.analytics.counts.unique_visitors'));
        $this->assertSame('browser_estimate', $stats->json('data.analytics.method.unique_visitors'));
        $this->assertFalse($stats->json('data.analytics.method.cross_device'));
        $this->assertSame(['visit' => 0, 'tracked_click' => 2, 'redirect' => 2, 'filtered' => 1], $stats->json('data.analytics.stages'));
    }

    public function test_a_visitor_who_asks_not_to_be_followed_is_counted_and_not_stored(): void
    {
        $link = $this->make();

        $response = $this->withHeaders(['User-Agent' => self::PHONE_UA, 'Sec-GPC' => '1'])->get("/t/{$link['token']}?fbclid=ZZ");

        $response->assertRedirect();
        $this->assertNull($response->getCookie(Visitor::COOKIE, false));
        $this->assertStringNotContainsString('mt_vid', (string) $response->headers->get('Location'));
        $event = $this->asTenant($this->t['tenant'], fn () => TrackingEvent::where('event_type', 'click')->sole());
        $this->assertNull($event->visitor_id);
        $this->assertNull($event->ip_hash);
        $this->assertNull($event->click_id);
        $this->assertSame('denied', $event->consent);
    }

    public function test_the_safe_test_opens_the_real_destination_and_counts_nothing(): void
    {
        $link = $this->make();

        $test = $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/links/{$link['id']}/test")->assertOk()->json('data.test');
        $this->assertTrue($test['allowed']);
        $this->assertSame('nargis.example', $test['host']);
        $this->assertStringContainsString('mt_test='.TestToken::for($link['token']), $test['open_url']);

        $path = parse_url($test['open_url'], PHP_URL_PATH).'?'.parse_url($test['open_url'], PHP_URL_QUERY);
        $this->tap(ltrim(substr($path, 3), '/'), [], '')->assertStatus(302);
        $this->withHeaders(['User-Agent' => self::PHONE_UA])->get($path)->assertRedirect();
        $this->assertSame([], $this->counts($link['token']));

        // A made-up test word does not get a free pass.
        $this->withHeaders(['User-Agent' => self::PHONE_UA])->get("/t/{$link['token']}?mt_test=guess")->assertRedirect();
        $this->assertSame(1, $this->counts($link['token'])['click']);
    }

    // ------------------------------------------------------------ where a link may lead

    public function test_a_web_destination_must_be_on_an_approved_host(): void
    {
        $post = fn (string $url) => $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/links', ['name' => 'x', 'channel' => 'meta', 'destination_type' => 'web', 'destination_url' => $url]);

        $post('https://evil.example/phish')->assertStatus(422)->assertJsonPath('errors.destination_url.0', 'approve_host:evil.example');
        $post('https://nargis.example/ok')->assertCreated();
        $post('https://shop.nargis.example/ok')->assertCreated();   // a subdomain of an approved host
        $post('https://nargis.example.evil.example/')->assertStatus(422);
    }

    public function test_addresses_that_point_inward_or_hide_a_credential_are_refused_even_when_typed_with_care(): void
    {
        foreach (['http://localhost/admin', 'http://127.0.0.1/', 'http://169.254.169.254/latest/meta-data', 'http://10.0.0.5/', 'http://[::1]/', 'http://2130706433/', 'https://intranet/'] as $url) {
            $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/approved-hosts', ['host' => $url])->assertStatus(422);
        }

        foreach (['http://localhost/admin', 'http://127.0.0.1/', 'http://169.254.169.254/latest/meta-data', 'http://10.0.0.5/', 'http://[::1]/', 'http://2130706433/', 'https://user:pw@nargis.example/', 'https://intranet/', 'ftp://nargis.example/', 'javascript:alert(1)'] as $url) {
            $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/links', ['name' => 'x', 'destination_type' => 'web', 'destination_url' => $url])->assertStatus(422);
        }
    }

    public function test_removing_an_approved_host_stops_its_links_from_redirecting(): void
    {
        $link = $this->make();
        $this->tap($link['token'])->assertRedirect();

        $host = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/approved-hosts')->json('data.hosts.0.id');
        $this->actingAs($this->t['admin'])->deleteJson("/api/v1/tracking/approved-hosts/{$host}")->assertOk();

        $this->tap($link['token'])->assertNotFound();
    }

    public function test_a_stranger_with_no_workspace_is_sent_on_and_only_by_the_links_own_list(): void
    {
        $link = $this->make();
        $other = $this->provisionTenant('Other Co');
        app('auth')->forgetGuards();

        // As a real visitor arrives: nobody is signed in and no workspace is active (the tests above still carry the admin's).
        app(TenantContext::class)->clear();
        $this->tap($link['token'])->assertStatus(302);

        // Another workspace approving the host opens nothing here once this one has taken it off its own list.
        $this->asTenant($this->t['tenant'], fn () => TrackingApprovedHost::query()->delete());
        $this->asTenant($other['tenant'], fn () => TrackingApprovedHost::create(['host' => 'nargis.example']));
        app(TenantContext::class)->clear();
        $this->tap($link['token'])->assertNotFound();
    }

    public function test_a_request_parameter_can_never_name_the_destination(): void
    {
        $link = $this->make();

        foreach (['to', 'url', 'redirect', 'next', 'dest', 'destination_url', 'r'] as $name) {
            $response = $this->tap($link['token'], [], "?{$name}=https://evil.example/");
            $this->assertSame('nargis.example', parse_url($response->headers->get('Location'), PHP_URL_HOST));
        }
    }

    public function test_a_whatsapp_link_is_built_from_a_number_with_a_short_reference(): void
    {
        $link = $this->make(['name' => 'واتساب سناب', 'destination_type' => 'whatsapp', 'destination_url' => null, 'whatsapp_number' => '0512345678', 'whatsapp_text' => 'مرحبا، أبغى تفاصيل']);

        $this->assertSame('whatsapp', $link['destination_type']);
        $this->assertSame('966512345678', $link['whatsapp']['number']);
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $link['whatsapp']['ref']);
        $this->assertStringStartsWith('https://wa.me/966512345678?text=', $link['destination_url']);
        $this->assertStringContainsString(rawurlencode('Ref: '.$link['whatsapp']['ref']), $link['destination_url']);

        $location = $this->tap($link['token'])->headers->get('Location');
        $this->assertSame($link['destination_url'], $location);
        $this->assertStringNotContainsString('mt_vid', $location, 'no identifier is put in a chat address');
        // The tap is a link click, shown as a click — not as a message.
        $this->assertSame(1, $this->counts($link['token'])['whatsapp_click']);

        // Editing the opening message keeps the same reference, so printed copies keep matching.
        $edited = $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/links/{$link['id']}", ['whatsapp_text' => 'أهلا'])->assertOk()->json('data.link');
        $this->assertSame($link['whatsapp']['ref'], $edited['whatsapp']['ref']);
        $this->assertStringContainsString(rawurlencode('أهلا'), $edited['destination_url']);
        $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/links', ['name' => 'x', 'destination_type' => 'whatsapp', 'whatsapp_number' => 'abc'])->assertStatus(422);
    }

    // ------------------------------------------------------------ the edit log

    public function test_changing_a_destination_is_logged_and_never_rewrites_what_was_already_counted(): void
    {
        $link = $this->make(['utm_source' => 'snapchat', 'utm_campaign' => 'old']);
        $this->tap($link['token'])->assertRedirect();
        $before = $this->asTenant($this->t['tenant'], fn () => TrackingEvent::where('event_type', 'click')->sole());

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/links/{$link['id']}", ['destination_url' => 'https://nargis.example/new', 'utm_campaign' => 'new', 'reason' => 'صفحة جديدة'])->assertOk();

        $log = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/links/{$link['id']}/revisions")->assertOk();
        $this->assertSame(['destination_changed', 'created'], array_column($log->json('data.revisions'), 'action'));
        $latest = $log->json('data.revisions.0');
        $this->assertSame('https://nargis.example/p', $latest['changes']['before']['destination_url']);
        $this->assertSame('https://nargis.example/new', $latest['changes']['after']['destination_url']);
        $this->assertSame(['utm_campaign'], $latest['changes']['affects_attribution']);
        $this->assertSame('صفحة جديدة', $latest['reason']);
        $this->assertSame(2, $log->json('data.revision'));

        // The past stays what it was; the future follows the edit — and says which version earned it.
        $this->assertSame('old', $this->asTenant($this->t['tenant'], fn () => $before->fresh()->utm_campaign));
        $this->travel(30)->seconds();
        $this->tap($link['token'])->assertRedirect();
        $after = $this->asTenant($this->t['tenant'], fn () => TrackingEvent::where('event_type', 'click')->orderByDesc('id')->first());
        $this->assertSame('new', $after->utm_campaign);
        $this->assertSame(2, $after->meta['rev']);
        $this->assertSame(1, $before->meta['rev']);
    }

    public function test_pausing_and_resuming_are_logged_and_a_paused_link_goes_nowhere(): void
    {
        $link = $this->make();
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/links/{$link['id']}", ['is_active' => false])->assertOk();
        $this->tap($link['token'])->assertNotFound();
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/links/{$link['id']}", ['is_active' => true])->assertOk();
        $this->tap($link['token'])->assertRedirect();

        $actions = array_column($this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/links/{$link['id']}/revisions")->json('data.revisions'), 'action');
        $this->assertSame(['resumed', 'paused', 'created'], $actions);
    }

    public function test_a_link_that_has_earned_clicks_cannot_move_to_another_project(): void
    {
        $other = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'الياسمين']));
        $link = $this->make();

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/links/{$link['id']}", ['project_id' => $other->uuid])->assertOk();   // nothing earned yet
        $this->tap($link['token']);
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/links/{$link['id']}", ['project_id' => $this->project->uuid])->assertStatus(422);
    }

    public function test_what_the_marketer_declares_stays_a_declaration(): void
    {
        $link = $this->make(['link_source' => ['platform' => 'snapchat', 'account' => 'حساب النرجس', 'campaign' => 'رمضان', 'adset' => 'رياض', 'ad' => 'فيديو 1', 'verified' => true]]);

        $this->assertSame('declared', $link['link_source']['kind']);
        $this->assertSame('رمضان', $link['link_source']['campaign']);
        $this->assertArrayNotHasKey('verified', $link['link_source']);
        $this->assertArrayNotHasKey('declared_by', $link['link_source']);
    }

    // ------------------------------------------------------------ isolation

    public function test_another_workspace_cannot_read_revisions_hosts_or_test_a_link(): void
    {
        $link = $this->make();
        $other = $this->provisionTenant('Other Co');

        $this->actingAs($other['admin'])->getJson("/api/v1/tracking/links/{$link['id']}/revisions")->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/tracking/links/{$link['id']}/test")->assertNotFound();
        $this->assertSame([], $this->actingAs($other['admin'])->getJson('/api/v1/tracking/approved-hosts')->json('data.hosts'));
        $this->assertSame([], $this->actingAs($other['admin'])->getJson('/api/v1/tracking/links')->json('data.links'));

        // Their approval of a host is theirs: it does not open that host to our workspace.
        $this->actingAs($other['admin'])->postJson('/api/v1/tracking/approved-hosts', ['host' => 'shared.example'])->assertCreated();
        $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/links', ['name' => 'x', 'destination_type' => 'web', 'destination_url' => 'https://shared.example/'])->assertStatus(422);
        $this->assertSame(0, $this->asTenant($other['tenant'], fn () => TrackingLinkRevision::count()));
    }

    public function test_a_sales_rep_cannot_approve_a_host_or_see_it_change(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson('/api/v1/tracking/approved-hosts', ['host' => 'x.example'])->assertForbidden();
    }

    // ------------------------------------------------------------ the list

    public function test_the_list_splits_devices_and_sources_and_groups_links_by_campaign(): void
    {
        $a = $this->make(['name' => 'أ']);
        $b = $this->make(['name' => 'ب']);

        $this->withHeaders(['User-Agent' => self::PHONE_UA, 'Referer' => 'https://l.instagram.com/'])->get("/t/{$a['token']}");
        $this->flushHeaders();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64) Chrome/120 Safari/537'])->get("/t/{$a['token']}");
        $this->withHeaders(['User-Agent' => self::PHONE_UA])->get("/t/{$b['token']}");

        $data = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/links')->assertOk()->json('data');
        $row = collect($data['links'])->firstWhere('token', $a['token']);
        $this->assertSame(1, $row['stats']['devices']['mobile']);
        $this->assertSame(1, $row['stats']['devices']['desktop']);
        $this->assertContains('l.instagram.com', array_column($row['stats']['sources'], 'source'));
        $this->assertContains('direct', array_column($row['stats']['sources'], 'source'));
        // No campaign on these two: they sit together under one group, not dropped; nobody is "ahead" on two taps.
        $this->assertCount(1, $data['campaigns']);
        $this->assertSame(2, $data['campaigns'][0]['links']);
        $this->assertSame(3, $data['campaigns'][0]['clicks']);
        $this->assertNull($data['campaigns'][0]['ahead']);
    }
}
