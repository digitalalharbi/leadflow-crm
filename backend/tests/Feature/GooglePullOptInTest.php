<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Services\Integrations\LeadPuller;
use App\Services\Integrations\ProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Google Ads reads lead forms only where one integration opted in; every existing webhook stays a push source. */
class GooglePullOptInTest extends TestCase
{
    use RefreshDatabase;

    private function google(array $t, array $config = [], array $credentials = [], string $name = 'نموذج جوجل'): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'google_ads', 'name' => $name, 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => $credentials + ['google_key' => 'k'], 'config' => $config,
        ]));
    }

    private function full(): array
    {
        return ['access_token' => 'tok', 'developer_token' => 'dev', 'customer_id' => '123-456-7890'];
    }

    public function test_an_existing_google_webhook_is_not_a_pull_source(): void
    {
        $a = $this->provisionTenant('Gp A');
        $b = $this->provisionTenant('Gp B');
        $push = $this->google($a, [], [], 'دفع');
        $other = $this->google($b, ['pull_lead_forms' => true], $this->full());
        $provider = app(ProviderRegistry::class)->get($push->provider);

        $this->assertFalse($provider->pullsLeads());
        $this->assertFalse($provider->pullsLeadsFor($push));
        $this->assertTrue($provider->pullsLeadsFor($other));

        $board = $this->actingAs($a['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data.sources');
        $this->assertSame('push', collect($board)->firstWhere('provider', 'google_ads')['mode']);

        $this->actingAs($b['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk();
        $this->assertSame('pull', collect($this->actingAs($b['admin'])->getJson('/api/v1/integrations/sync-health')->json('data.sources'))->firstWhere('provider', 'google_ads')['mode']);
    }

    public function test_the_opt_in_without_the_developer_token_is_not_configured_and_pulls_nothing(): void
    {
        Http::fake();
        $a = $this->provisionTenant('Gp C');
        $i = $this->google($a, ['pull_lead_forms' => true], ['access_token' => 'tok']);

        $this->assertFalse(app(ProviderRegistry::class)->get($i->provider)->isConfigured($i));
        $this->assertSame([], app(ProviderRegistry::class)->get($i->provider)->fetch($i));
        Http::assertNothingSent();
    }

    public function test_an_opted_in_source_reads_the_forms_answer_and_a_push_one_never_calls_google(): void
    {
        Http::fake(['googleads.googleapis.com/*' => Http::response(['results' => [['leadFormSubmissionData' => [
            'id' => 'lf-1', 'campaign' => 'customers/1/campaigns/777',
            'leadFormSubmissionFields' => [
                ['fieldType' => 'FULL_NAME', 'fieldValue' => 'سعد'], ['fieldType' => 'PHONE_NUMBER', 'fieldValue' => '0512345678'], ['fieldType' => 'EMAIL', 'fieldValue' => 's@example.test'],
            ]]]]])]);
        $a = $this->provisionTenant('Gp D');
        $pull = $this->google($a, ['pull_lead_forms' => true], $this->full());
        $provider = app(ProviderRegistry::class)->get($pull->provider);

        $rows = $this->asTenant($a['tenant'], fn () => $provider->fetch($pull));

        $this->assertCount(1, $rows);
        $this->assertSame(['provider_lead_id' => 'lf-1', 'campaign_id' => '777', 'full_name' => 'سعد', 'phone' => '0512345678', 'email' => 's@example.test'], $rows[0]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/customers/1234567890/googleAds:search') && $r->hasHeader('developer-token', 'dev'));

        Http::fake();
        $push = $this->google($a, [], [], 'دفع');
        $this->assertSame([], $provider->fetch($push));
        app(LeadPuller::class)->pull($a['tenant'], $push->fresh());
        Http::assertNothingSent();
    }
}
