<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Lead;
use App\Models\Project;
use App\Models\ReportShare;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Lead-to-revenue isolation sweep. It reads the router, so a route a later lane adds is covered
 * without anyone remembering to list it: one workspace's rows must never appear in another's
 * answers, whatever id, header or query it forges.
 */
class LeadToRevenueIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = 'ZQX-MARK-ALPHA';

    private array $a;

    private array $b;

    /** @var array<string, string> uuids of workspace A's rows */
    private array $ids = [];

    private string $phoneMark;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Co');
        $this->b = $this->provisionTenant('Beta Co');
        $this->phoneMark = '+96655'.self::uniqueDigits(7);

        $this->asTenant($this->a['tenant'], function () {
            $project = Project::create(['name' => self::MARK.' project']);
            $campaign = Campaign::create(['platform' => 'meta', 'name' => self::MARK.' campaign', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            $lead = Lead::create(['full_name' => self::MARK.' lead', 'phone_normalized' => $this->phoneMark, 'project_id' => $project->id]);
            DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $campaign->id]);
            $this->ids = ['lead' => $lead->uuid, 'project' => $project->uuid, 'campaign' => $campaign->uuid];
        });
    }

    /** @return list<LaravelRoute> */
    private function authenticatedGetRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $r) => in_array('GET', $r->methods(), true)
                && str_starts_with($r->uri(), 'api/v1/')
                && in_array('auth:sanctum', $r->gatherMiddleware(), true)
                && ! preg_match('#/(export|download|stream|qr)(/|$)|/(platform|support)/#', $r->uri()))
            ->values()->all();
    }

    private function fill(string $uri): ?string
    {
        $uuids = array_values($this->ids);
        $n = 0;
        $filled = preg_replace_callback('/\{(\w+)\??\}/', function ($m) use (&$n, $uuids) {
            return $m[1] === 'uuid' || str_ends_with($m[1], 'Uuid') ? $uuids[$n++ % count($uuids)] : '__none__';
        }, $uri);

        return $filled;
    }

    public function test_another_workspace_never_reads_a_marked_row_from_any_get_route(): void
    {
        $this->actingAs($this->b['admin']);
        $routes = $this->authenticatedGetRoutes();
        $this->assertNotEmpty($routes);

        $leaks = [];
        foreach ($routes as $route) {
            foreach ($this->ids as $uuid) {
                $uri = '/'.$this->fill(preg_replace('/\{uuid\??\}/', $uuid, $route->uri()));
                $response = $this->withHeaders([
                    'X-Tenant' => (string) $this->a['tenant']->id,
                    'X-Tenant-Id' => $this->a['tenant']->uuid ?? '',
                    'X-Project-Id' => $this->ids['project'],
                ])->getJson($uri.'?tenant_id='.$this->a['tenant']->id.'&project_id='.$this->ids['project'].'&q='.self::MARK);

                $body = (string) $response->baseResponse->getContent();
                if (str_contains($body, self::MARK) || str_contains($body, $this->phoneMark)) {
                    $leaks[] = $route->uri();
                }
            }
        }

        $this->assertSame([], array_values(array_unique($leaks)), 'a route answered workspace B with workspace A data');
    }

    public function test_the_owner_still_sees_their_own_marked_lead_so_the_sweep_can_fail(): void
    {
        $this->actingAs($this->a['admin']);
        $this->assertStringContainsString(self::MARK, (string) $this->getJson('/api/v1/leads')->baseResponse->getContent());
        $this->assertStringContainsString(self::MARK, (string) $this->getJson('/api/v1/leads/'.$this->ids['lead'])->baseResponse->getContent());
    }

    public function test_a_forged_project_header_does_not_widen_a_project_limited_person(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            $other = Project::create(['name' => 'Other']);
            Lead::create(['full_name' => 'Other project lead', 'phone_normalized' => '+96655'.self::uniqueDigits(7), 'project_id' => $other->id]);
        });

        $this->actingAs($this->a['admin']);
        $all = (int) $this->getJson('/api/v1/leads')->json('meta.total');
        $one = (int) $this->withHeaders(['X-Project-Id' => $this->ids['project']])->getJson('/api/v1/leads')->json('meta.total');
        $this->assertGreaterThan($one, $all);

        $this->actingAs($this->b['admin']);
        $this->withHeaders(['X-Project-Id' => $this->ids['project']])->getJson('/api/v1/leads')->assertOk()
            ->assertJsonMissing(['full_name' => self::MARK.' lead']);
    }

    public function test_every_write_route_refuses_a_foreign_uuid_without_a_server_error(): void
    {
        $this->actingAs($this->b['admin']);
        $bad = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || ! in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
                continue;
            }
            if (! array_intersect($route->methods(), ['PATCH', 'PUT', 'DELETE']) || ! preg_match('/\{uuid\}/', $route->uri()) || preg_match('#/(platform|support|auth)/#', $route->uri())) {
                continue;
            }
            $method = array_values(array_intersect($route->methods(), ['PATCH', 'PUT', 'DELETE']))[0];
            $status = $this->json($method, '/'.str_replace('{uuid}', $this->ids['lead'], $route->uri()), [])->getStatusCode();
            if ($status >= 500) {
                $bad[] = $method.' '.$route->uri().' '.$status;
            }
        }
        $this->assertSame([], $bad);
        $this->asTenant($this->a['tenant'], fn () => $this->assertSame(self::MARK.' lead', Lead::query()->where('uuid', $this->ids['lead'])->value('full_name')));
    }

    public function test_a_forged_oauth_state_creates_nothing_and_never_errors(): void
    {
        foreach (['meta', 'google_ads', 'tiktok', 'snapchat', 'linkedin'] as $platform) {
            $r = $this->get("/api/v1/oauth/ads/{$platform}/callback?code=x&state=forged-".str()->random(20));
            $this->assertLessThan(500, $r->getStatusCode(), $platform);
        }
        foreach (['gmail', 'outlook'] as $provider) {
            $this->assertLessThan(500, $this->get("/api/v1/oauth/mailbox/{$provider}/callback?code=x&state=forged")->getStatusCode(), $provider);
        }
        $this->assertSame(0, DB::table('ad_connections')->count());
    }

    public function test_unsigned_or_unknown_webhooks_are_refused_and_create_no_lead(): void
    {
        $before = DB::table('leads')->count();
        $payload = ['name' => 'Forged', 'phone' => '0551234567', 'tenant_id' => $this->a['tenant']->id];

        $this->postJson('/api/v1/integrations/webhooks/'.str()->random(24).'/leads', $payload)->assertStatus(401);
        $this->postJson('/api/v1/integrations/snapchat/webhook/'.str()->random(24), $payload)->assertStatus(401);
        $this->assertLessThan(500, $this->postJson('/api/v1/integrations/meta/webhook', ['object' => 'page', 'entry' => []])->getStatusCode());
        $this->assertSame($before, DB::table('leads')->count());
    }

    public function test_forged_public_tokens_answer_not_found(): void
    {
        $this->getJson('/api/v1/public/landing/'.str()->random(20))->assertNotFound();
        $this->postJson('/api/v1/public/landing/'.str()->random(20).'/submit', ['name' => 'x', 'phone' => '0551234567', 'tenant_id' => $this->a['tenant']->id])->assertNotFound();
        $this->getJson('/api/v1/shared/reports/'.str()->random(40))->assertNotFound();
        $this->getJson('/api/v1/shared/reports/'.str()->random(40).'/export')->assertNotFound();
    }

    public function test_a_report_link_shows_only_its_own_workspace(): void
    {
        $this->actingAs($this->a['admin']);
        $token = basename($this->postJson('/api/v1/report-shares', ['name' => 'A', 'template' => 'executive'])->assertCreated()->json('data.share.url'));

        $this->actingAs($this->b['admin']);
        $this->asTenant($this->b['tenant'], fn () => Lead::create(['full_name' => 'Beta lead', 'phone_normalized' => '+96655'.self::uniqueDigits(7)]));

        $body = (string) $this->getJson("/api/v1/shared/reports/{$token}")->assertOk()->baseResponse->getContent();
        $this->assertStringNotContainsString('Beta lead', $body);
        $this->assertStringNotContainsString('Beta Co', $body);
        $this->assertSame(1, ReportShare::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
    }
}
