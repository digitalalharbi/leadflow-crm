<?php

namespace Tests\Feature;

use App\Domain\Tracking\External\ExternalFormKeys;
use App\Domain\Tracking\Forms\FormSchema;
use App\Models\FormPublicKey;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * A form on the customer's own website: keys scoped to one form, an origin policy for the browser path, a signature for the
 * server path, and the very same pipeline as the hosted page — so a lead, a campaign and a duplicate rule are the server's.
 * Tenant isolation: `test_a_rival_can_neither_see_nor_make_nor_use_keys_of_this_workspace`.
 */
class ExternalFormKeysTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private LandingForm $form;

    private string $site = 'https://www.example-clinic.sa';

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('x');
        $this->t = $this->provisionTenant('External Co');
        $this->rival = $this->provisionTenant('Rival External Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع الموقع']));
        $this->form = $this->asTenant($this->t['tenant'], fn () => LandingForm::create([
            'project_id' => $project->id, 'name' => 'نموذج الموقع', 'status' => 'published', 'headline' => 'سجّل', 'cta_label' => 'أرسل', 'consent_required' => true,
            'fields' => app(FormSchema::class)->normalize([
                ['key' => 'name', 'type' => 'text', 'label' => 'الاسم', 'required' => true, 'mapping' => 'lead.full_name'],
                ['key' => 'mobile', 'type' => 'phone', 'label' => 'الجوال', 'required' => true, 'mapping' => 'lead.phone'],
            ]),
        ]));
        $link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create([
            'token' => 'ext'.random_int(100000, 999999), 'name' => 'رابط الموقع', 'channel' => 'snapchat', 'mode' => 'landing', 'landing_form_id' => $this->form->id,
            'project_id' => $project->id, 'utm_source' => 'snapchat', 'utm_campaign' => 'site_dec',
        ]));
        $this->form->forceFill(['default_link_id' => $link->id])->saveQuietly();
    }

    /** @return array{id:string, public:string, secret:string} */
    private function makeKey(array $origins = ['https://www.example-clinic.sa'], ?array $as = null): array
    {
        $r = $this->actingAs(($as ?? $this->t)['admin'])->postJson("/api/v1/tracking/forms/{$this->form->uuid}/keys", ['name' => 'موقع العيادة', 'origins' => $origins])->assertCreated();

        return ['id' => $r->json('data.key.id'), 'public' => $r->json('data.public_key'), 'secret' => $r->json('data.signing_secret')];
    }

    private function body(array $over = []): array
    {
        return $over + ['submission_id' => (string) str()->uuid(), 'consent' => true, 'answers' => ['name' => 'عميل من الموقع', 'mobile' => '0551234567']];
    }

    private function signed(string $key, string $secret, array $body, ?int $at = null, ?string $tamper = null)
    {
        $raw = json_encode($body);
        $t = $at ?? time();
        $sig = hash_hmac('sha256', $t.'.'.$raw, $secret);

        return $this->call('POST', "/api/v1/public/external/{$key}/webhook", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MOHTAM_SIGNATURE' => "t={$t},v1={$sig}"], $tamper ?? $raw);
    }

    public function test_the_key_and_secret_are_shown_once_and_held_as_a_hash_and_ciphertext(): void
    {
        $k = $this->makeKey();

        $this->assertStringStartsWith('mtpk_', $k['public']);
        $this->assertStringStartsWith('mtsk_', $k['secret']);

        $row = DB::table('form_public_keys')->first();
        $this->assertSame(hash('sha256', $k['public']), $row->key_hash);
        $this->assertStringNotContainsString($k['public'], json_encode($row));
        $this->assertStringNotContainsString($k['secret'], json_encode($row));
        $this->assertNotSame($k['secret'], $row->signing_secret);

        $list = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->form->uuid}/keys")->assertOk();
        $this->assertStringNotContainsString($k['public'], $list->getContent());
        $this->assertStringNotContainsString($k['secret'], $list->getContent());
        $this->assertSame(substr($k['public'], 0, 9), $list->json('data.keys.0.prefix'));
    }

    public function test_a_page_on_an_allowed_origin_submits_once_and_a_retry_is_the_same_lead(): void
    {
        $k = $this->makeKey();
        $body = $this->body();

        $first = $this->postJson("/api/v1/public/external/{$k['public']}/submit", $body, ['Origin' => $this->site])->assertOk();
        $this->assertFalse($first->json('data.duplicate'));
        $again = $this->postJson("/api/v1/public/external/{$k['public']}/submit", $body, ['Origin' => $this->site])->assertOk();
        $this->assertTrue($again->json('data.duplicate'));

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->sole();
        $this->assertSame($this->form->project_id, $lead->project_id);
        $this->assertSame('site_dec', $lead->utm_campaign);

        $types = TrackingEvent::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->pluck('event_type')->all();
        $this->assertSame(1, count(array_keys($types, 'form_submit', true)));
        $this->assertSame(1, count(array_keys($types, 'lead_accepted', true)));

        $submit = TrackingEvent::withoutGlobalScopes()->where('event_type', 'form_submit')->sole();
        $this->assertNotNull($submit->meta['external_key']);
        $this->assertSame(1, (int) DB::table('form_public_keys')->value('accepted_count'));
    }

    public function test_an_origin_the_key_does_not_list_is_refused_and_makes_nothing(): void
    {
        $k = $this->makeKey();

        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body(), ['Origin' => 'https://evil.example'])->assertForbidden()->assertJsonPath('errors._key', 'origin_not_allowed');
        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body())->assertForbidden();

        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
        $this->assertSame(2, (int) DB::table('form_public_keys')->value('refused_count'));
    }

    public function test_a_key_with_no_origins_has_no_browser_path_only_the_signed_one(): void
    {
        $k = $this->makeKey([]);

        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body(), ['Origin' => $this->site])->assertForbidden();
        $this->signed($k['public'], $k['secret'], $this->body())->assertOk();
    }

    public function test_a_signed_webhook_makes_a_lead_and_a_bad_stale_or_tampered_one_makes_nothing(): void
    {
        $k = $this->makeKey([]);

        $this->signed($k['public'], $k['secret'], $this->body())->assertOk();
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());

        $this->signed($k['public'], 'mtsk_'.str_repeat('x', 40), $this->body())->assertUnauthorized();
        $this->signed($k['public'], $k['secret'], $this->body(), at: time() - 3600)->assertUnauthorized();
        $this->signed($k['public'], $k['secret'], $this->body(), at: time() + 3600)->assertUnauthorized();
        $this->signed($k['public'], $k['secret'], $this->body(), tamper: json_encode($this->body(['answers' => ['name' => 'x', 'mobile' => '0559999999']])))->assertUnauthorized();
        $this->postJson("/api/v1/public/external/{$k['public']}/webhook", $this->body())->assertUnauthorized();

        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
    }

    public function test_a_replayed_webhook_is_the_same_submission(): void
    {
        $k = $this->makeKey([]);
        $body = $this->body();

        $this->signed($k['public'], $k['secret'], $body)->assertOk();
        $this->signed($k['public'], $k['secret'], $body)->assertOk()->assertJsonPath('data.duplicate', true);

        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
    }

    public function test_the_server_judges_the_answers_not_the_caller(): void
    {
        $k = $this->makeKey();

        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body(['answers' => ['name' => 'س', 'mobile' => '123']]), ['Origin' => $this->site])->assertUnprocessable();
        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body(['consent' => false]), ['Origin' => $this->site])->assertUnprocessable();
        // Nothing the caller sends picks the project: an unknown field changes nothing.
        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body(['project_id' => 999, 'tenant_id' => $this->rival['tenant']->id]), ['Origin' => $this->site])->assertOk();

        $this->assertSame($this->form->project_id, Lead::withoutGlobalScopes()->sole()->project_id);
        $this->assertSame($this->t['tenant']->id, Lead::withoutGlobalScopes()->sole()->tenant_id);
    }

    public function test_a_revoked_key_an_unpublished_form_and_a_made_up_key_are_the_same_not_found(): void
    {
        $k = $this->makeKey();

        $this->postJson('/api/v1/public/external/mtpk_'.str_repeat('Z', 32).'/submit', $this->body(), ['Origin' => $this->site])->assertNotFound();

        $this->actingAs($this->t['admin'])->deleteJson("/api/v1/tracking/forms/{$this->form->uuid}/keys/{$k['id']}")->assertOk()->assertJsonPath('data.key.status', 'revoked');
        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body(), ['Origin' => $this->site])->assertNotFound();

        $k2 = $this->makeKey();
        $this->asTenant($this->t['tenant'], fn () => $this->form->forceFill(['status' => 'paused'])->saveQuietly());
        $this->postJson("/api/v1/public/external/{$k2['public']}/submit", $this->body(), ['Origin' => $this->site])->assertNotFound();
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_a_rival_can_neither_see_nor_make_nor_use_keys_of_this_workspace(): void
    {
        $k = $this->makeKey();

        $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$this->form->uuid}/keys")->assertNotFound();
        $this->actingAs($this->rival['admin'])->postJson("/api/v1/tracking/forms/{$this->form->uuid}/keys", ['name' => 'x'])->assertNotFound();
        $this->actingAs($this->rival['admin'])->deleteJson("/api/v1/tracking/forms/{$this->form->uuid}/keys/{$k['id']}")->assertNotFound();
        $this->actingAs($this->rival['admin'])->patchJson("/api/v1/tracking/forms/{$this->form->uuid}/keys/{$k['id']}", ['origins' => ['https://evil.example']])->assertNotFound();

        // The key can only ever write into the workspace of its own form.
        $this->postJson("/api/v1/public/external/{$k['public']}/submit", $this->body(), ['Origin' => $this->site])->assertOk();
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->rival['tenant']->id)->count());
        $this->assertSame(0, TrackingEvent::withoutGlobalScopes()->where('tenant_id', $this->rival['tenant']->id)->count());
        $this->assertSame(1, (int) FormPublicKey::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->value('accepted_count'));

        // A second workspace's own keys never show in the first's list.
        $this->assertCount(1, $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->form->uuid}/keys")->json('data.keys'));
    }

    public function test_only_a_manager_can_make_keys_and_origins_are_checked(): void
    {
        $sales = $this->makeUser($this->t['tenant']);

        $this->actingAs($sales)->postJson("/api/v1/tracking/forms/{$this->form->uuid}/keys", ['name' => 'x'])->assertForbidden();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->form->uuid}/keys", ['name' => 'x', 'origins' => ['*']])->assertUnprocessable();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->form->uuid}/keys", ['name' => 'x', 'origins' => ['http://site.sa']])->assertUnprocessable();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->form->uuid}/keys", ['name' => 'x', 'origins' => ['https://site.sa/path']])->assertUnprocessable();
    }

    public function test_origin_rules_and_wildcards(): void
    {
        $n = ExternalFormKeys::normalizeOrigins(['HTTPS://Site.sa', 'https://*.shop.sa', 'https://*.com', 'http://localhost:3000', 'https://site.sa']);
        $this->assertSame(['https://site.sa', 'https://*.shop.sa', 'http://localhost:3000'], $n['origins']);
        $this->assertSame(['https://*.com'], $n['errors']);

        $key = new FormPublicKey(['allowed_origins' => ['https://*.shop.sa', 'https://site.sa']]);
        $this->assertTrue(ExternalFormKeys::originAllowed($key, 'https://a.shop.sa'));
        $this->assertTrue(ExternalFormKeys::originAllowed($key, 'https://a.b.shop.sa'));
        $this->assertFalse(ExternalFormKeys::originAllowed($key, 'https://shop.sa'));
        $this->assertFalse(ExternalFormKeys::originAllowed($key, 'https://evilshop.sa'));
        $this->assertFalse(ExternalFormKeys::originAllowed($key, 'https://a.shop.sa.evil.com'));
        $this->assertFalse(ExternalFormKeys::originAllowed($key, 'http://site.sa'));
        $this->assertFalse(ExternalFormKeys::originAllowed($key, null));
    }

    public function test_the_sdk_is_a_small_script_that_names_no_key(): void
    {
        $r = $this->get('/api/v1/public/external/sdk.js')->assertOk();

        $this->assertStringContainsString('javascript', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('data-mohtam-form', $r->getContent());
        $this->assertStringNotContainsString('mtpk_', preg_replace('/KEY\.slice[^;]*;/', '', $r->getContent()) ?? '');
        $this->assertLessThan(5000, strlen($r->getContent()));
    }
}
