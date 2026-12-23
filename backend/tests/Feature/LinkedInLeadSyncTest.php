<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Platform\PlatformSettings;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\Lead;
use App\Services\Integrations\LeadPuller;
use App\Services\Integrations\Providers\LinkedInLeadProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** LinkedIn leads over the approved account: the right request, answers read through the form, formats collapse to one lead. */
class LinkedInLeadSyncTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        $this->a = $this->provisionTenant('Li Alpha');
        $this->b = $this->provisionTenant('Li Beta');
        config(['integrations.linkedin.client_id' => 'id', 'integrations.linkedin.client_secret' => 'sec']);
    }

    private function approve(array $t, string $token): Integration
    {
        $this->asTenant($t['tenant'], fn () => AdConnection::create([
            'platform' => 'linkedin', 'credentials' => ['access_token' => $token], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true,
        ]));
        $this->actingAs($t['admin'])->postJson('/api/v1/ad-connections/linkedin/leads', ['account_id' => '5001'])->assertOk();
        app('auth')->forgetGuards();

        return Integration::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->where('provider', 'linkedin')->sole();
    }

    private function element(string $id, string $phone): array
    {
        return [
            'id' => $id, 'submittedAt' => now()->getTimestampMs(), 'leadType' => 'SPONSORED',
            'versionedLeadGenFormUrn' => 'urn:li:versionedLeadGenForm:(urn:li:leadGenForm:3162,1)',
            'associatedEntity' => ['associatedCreative' => 'urn:li:sponsoredCreative:777'],
            'formResponse' => ['answers' => [
                ['questionId' => 11, 'answerDetails' => ['textQuestionAnswer' => ['answer' => 'Nora']]],
                ['questionId' => 12, 'answerDetails' => ['textQuestionAnswer' => ['answer' => $phone]]],
            ]],
        ];
    }

    private function fakeLinkedIn(array $elements): void
    {
        Http::fake([
            'api.linkedin.com/rest/leadForms/*' => Http::response(['questions' => [['questionId' => 11, 'predefinedField' => 'FIRST_NAME'], ['questionId' => 12, 'predefinedField' => 'PHONE_NUMBER']]]),
            'api.linkedin.com/rest/leadFormResponses*' => Http::response(['elements' => $elements]),
        ]);
    }

    public function test_leads_come_in_with_the_borrowed_token_and_the_documented_request(): void
    {
        $integration = $this->approve($this->a, 'a-token');
        $this->fakeLinkedIn([$this->element('r1', '0512345678'), $this->element('r2', '+966 51 234 5678')]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(LeadPuller::class)->pull($this->a['tenant'], $integration));

        $this->assertNull($result['error']);
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count(), 'one person written two ways is one lead');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/rest/leadFormResponses?q=owner&owner=(sponsoredAccount:urn%3Ali%3AsponsoredAccount%3A5001)')
            && str_contains($r->url(), 'leadType=(leadType:SPONSORED)')
            && $r->hasHeader('Authorization', 'Bearer a-token') && $r->hasHeader('X-Restli-Protocol-Version', '2.0.0') && $r->hasHeader('LinkedIn-Version'));

        // The next round takes nothing twice.
        $again = $this->asTenant($this->a['tenant'], fn () => app(LeadPuller::class)->pull($this->a['tenant'], $integration->fresh()));
        $this->assertSame(2, $again['skipped']);
    }

    public function test_a_form_that_cannot_be_read_still_recognises_an_email_and_a_phone_by_shape(): void
    {
        $integration = $this->approve($this->a, 'a-token');
        Http::fake([
            'api.linkedin.com/rest/leadForms/*' => Http::response([], 403),
            'api.linkedin.com/rest/leadFormResponses*' => Http::response(['elements' => [$this->element('r9', '0555555555')]]),
        ]);

        $rows = app(LinkedInLeadProvider::class)->fetch($integration->forceFill(['credentials' => ['access_token' => 't', 'account_id' => '5001']]));

        $this->assertSame('0555555555', $rows[0]['phone']);
    }

    public function test_a_refusal_reads_as_reconnect_and_never_stores_a_lead(): void
    {
        $integration = $this->approve($this->a, 'revoked');
        Http::fake(['api.linkedin.com/*' => Http::response(['status' => 403], 403)]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(LeadPuller::class)->pull($this->a['tenant'], $integration));

        $this->assertStringContainsString('403', (string) $result['error']);
        $this->assertSame(Integration::ERROR, $integration->fresh()->status);
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_each_workspace_reads_with_its_own_token_and_gets_only_its_own_leads(): void
    {
        $ia = $this->approve($this->a, 'token-of-a');
        $ib = $this->approve($this->b, 'token-of-b');
        $this->fakeLinkedIn([$this->element('r1', '0501111111')]);

        $this->asTenant($this->a['tenant'], fn () => app(LeadPuller::class)->pull($this->a['tenant'], $ia));

        Http::assertNotSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer token-of-b'));
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
        $this->assertNotNull($ib->id);
    }

    public function test_the_lead_scope_is_asked_for_only_when_the_console_says_the_program_is_approved(): void
    {
        $url = fn () => app(AdOAuth::class)->authorizeUrl('linkedin', 'state');

        $this->assertStringNotContainsString('leadgen', $url());

        app(PlatformSettings::class)->put('linkedin.lead_sync', '1', null);
        app(PlatformSettings::class)->apply();

        $this->assertStringContainsString('r_marketing_leadgen_automation', urldecode($url()));
    }
}
