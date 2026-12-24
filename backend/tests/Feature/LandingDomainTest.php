<?php

namespace Tests\Feature;

use App\Domain\Mail\DnsLookup;
use App\Domain\Tracking\Domains\CustomDomains;
use App\Models\LandingForm;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A custom domain is a claim and a DNS proof — ownership only. Serving and TLS are external and never claimed.
 * Tenant isolation: `test_a_rival_cannot_see_verify_or_remove_this_workspaces_domain_nor_attach_to_its_page`.
 */
class LandingDomainTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    /** @var array<string,array<int,array<int,array<string,mixed>>>> */
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Domain Co');
        $this->rival = $this->provisionTenant('Rival Domain Co');
        $this->app->instance(DnsLookup::class, new class($this->dns) extends DnsLookup
        {
            public function __construct(public array &$records) {}

            public function __invoke(string $host, int $type): array
            {
                return $this->records[$host][$type] ?? [];
            }
        });
    }

    private function claim(array $as, string $host = 'offers.clinic.sa', array $extra = [])
    {
        return $this->actingAs($as['admin'])->postJson('/api/v1/tracking/domains', ['hostname' => $host] + $extra);
    }

    private function publish(string $host, string $value, string $as = 'txt'): void
    {
        $this->app->make(DnsLookup::class)->records['_mohtam-verify.'.$host][DNS_TXT] = [[$as => $value]];
    }

    public function test_a_claim_says_exactly_what_to_publish_and_is_pending_and_never_served(): void
    {
        $d = $this->claim($this->t, 'HTTPS://Offers.Clinic.sa/')->assertCreated()->json('data.domain');

        $this->assertSame('offers.clinic.sa', $d['hostname']);
        $this->assertSame('pending', $d['status']);
        $this->assertSame('TXT', $d['record']['type']);
        $this->assertSame('_mohtam-verify.offers.clinic.sa', $d['record']['name']);
        $this->assertStringStartsWith('mohtam-verify=', $d['record']['value']);
        $this->assertSame('BLOCKED_EXTERNAL', $d['service']);
    }

    public function test_the_right_record_verifies_and_a_wrong_or_missing_one_does_not(): void
    {
        $d = $this->claim($this->t)->json('data.domain');

        $r = $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->assertOk();
        $this->assertSame('no_record', $r->json('data.result'));
        $this->assertSame('pending', $r->json('data.domain.status'));

        Cache::flush();
        $this->publish('offers.clinic.sa', 'mohtam-verify=not-the-token');
        $this->assertSame('mismatch', $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->json('data.result'));

        Cache::flush();
        $this->publish('offers.clinic.sa', $d['record']['value']);
        $r = $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->assertOk();
        $this->assertSame('ok', $r->json('data.result'));
        $this->assertSame('verified', $r->json('data.domain.status'));
        $this->assertNotNull($r->json('data.domain.verified_at'));
        // Proven ownership is not a live site.
        $this->assertSame('BLOCKED_EXTERNAL', $r->json('data.domain.service'));
    }

    public function test_a_record_that_disappears_lapses_the_domain(): void
    {
        $d = $this->claim($this->t)->json('data.domain');
        $this->publish('offers.clinic.sa', $d['record']['value']);
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->assertOk();

        Cache::flush();
        $this->app->make(DnsLookup::class)->records = [];
        $r = $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->assertOk();

        $this->assertSame('lapsed', $r->json('data.domain.status'));
    }

    public function test_checking_is_paced_so_a_held_button_cannot_hammer_the_resolver(): void
    {
        $d = $this->claim($this->t)->json('data.domain');

        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->assertOk();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->assertStatus(429);
    }

    public function test_one_workspace_holds_a_name_verified_and_the_other_is_told_it_is_taken(): void
    {
        $mine = $this->claim($this->t)->json('data.domain');
        $theirs = $this->claim($this->rival)->assertCreated()->json('data.domain');
        $this->assertNotSame($mine['record']['value'], $theirs['record']['value']);

        // Each proves with its OWN token: the record that proves one does not prove the other.
        $this->publish('offers.clinic.sa', $mine['record']['value']);
        $this->assertSame('verified', $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/domains/{$mine['id']}/verify")->json('data.domain.status'));
        $this->assertSame('mismatch', $this->actingAs($this->rival['admin'])->postJson("/api/v1/tracking/domains/{$theirs['id']}/verify")->json('data.result'));

        // Even if the name later carries both records, only one holder can be verified.
        $this->app->make(DnsLookup::class)->records['_mohtam-verify.offers.clinic.sa'][DNS_TXT][] = ['txt' => $theirs['record']['value']];
        Cache::flush();
        $r = $this->actingAs($this->rival['admin'])->postJson("/api/v1/tracking/domains/{$theirs['id']}/verify");
        $this->assertSame('taken', $r->json('data.result'), $r->getContent());
        $this->assertSame(1, DB::table('landing_domains')->where('status', 'verified')->count());
    }

    public function test_what_cannot_be_claimed(): void
    {
        foreach (['localhost', '10.0.0.1', 'not a host', 'a.local', '*.clinic.sa', 'clinic', 'host:8080'] as $bad) {
            $this->claim($this->t, $bad)->assertUnprocessable();
        }

        config(['app.url' => 'https://mohtam.pro']);
        $this->assertSame('platform', CustomDomains::normalize('www.mohtam.pro')['problem']);
        $this->assertSame('platform', CustomDomains::normalize('mohtam.pro')['problem']);
        $this->assertNull(CustomDomains::normalize('mohtam.pro.evil.com')['problem']);
        $this->claim($this->t)->assertCreated();
        $this->claim($this->t)->assertUnprocessable();
    }

    public function test_the_page_a_domain_is_for_must_be_this_workspaces_own(): void
    {
        $project = $this->asTenant($this->rival['tenant'], fn () => Project::create(['name' => 'مشروع الخصم']));
        $foreign = $this->asTenant($this->rival['tenant'], fn () => LandingForm::create(['project_id' => $project->id, 'name' => 'صفحة الخصم', 'status' => 'draft', 'headline' => 'x', 'cta_label' => 'x', 'fields' => []]));

        $this->claim($this->t, 'a.clinic.sa', ['form_id' => $foreign->uuid])->assertNotFound();
    }

    public function test_a_rival_cannot_see_verify_or_remove_this_workspaces_domain_nor_attach_to_its_page(): void
    {
        $d = $this->claim($this->t)->json('data.domain');

        $this->assertSame([], $this->actingAs($this->rival['admin'])->getJson('/api/v1/tracking/domains')->json('data.domains'));
        $this->actingAs($this->rival['admin'])->postJson("/api/v1/tracking/domains/{$d['id']}/verify")->assertNotFound();
        $this->actingAs($this->rival['admin'])->deleteJson("/api/v1/tracking/domains/{$d['id']}")->assertNotFound();
        $this->assertCount(1, $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/domains')->json('data.domains'));
    }

    public function test_only_a_manager_claims_and_removing_frees_the_name(): void
    {
        $sales = $this->makeUser($this->t['tenant']);
        $this->actingAs($sales)->postJson('/api/v1/tracking/domains', ['hostname' => 'x.clinic.sa'])->assertForbidden();

        $d = $this->claim($this->t)->json('data.domain');
        $this->actingAs($this->t['admin'])->deleteJson("/api/v1/tracking/domains/{$d['id']}")->assertOk();
        $this->claim($this->t)->assertCreated();
    }
}
