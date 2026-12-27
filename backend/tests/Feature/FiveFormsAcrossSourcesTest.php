<?php

namespace Tests\Feature;

use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\IntegrationCatchup;
use App\Models\Lead;
use App\Services\Integrations\LeadPuller;
use App\Services\Integrations\SourceCatchUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A number written the five ways is one customer whichever source brings it, and a returning number never crosses workspaces. */
class FiveFormsAcrossSourcesTest extends TestCase
{
    use RefreshDatabase;

    private const FIVE = ['0512345678', '512345678', '966512345678', '+966 51 234 5678', '٠٥١٢٣٤٥٦٧٨'];

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        config(['integrations.linkedin.client_id' => 'id', 'integrations.linkedin.client_secret' => 'sec']);
        $this->a = $this->provisionTenant('Five A');
        $this->b = $this->provisionTenant('Five B');
    }

    private function leads(array $t): int
    {
        return Lead::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->count();
    }

    private function meta(array $t): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'meta', 'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok'], 'config' => ['form_id' => '777'],
        ]));
    }

    private function linkedin(array $t): Integration
    {
        $this->asTenant($t['tenant'], fn () => AdConnection::create(['platform' => 'linkedin', 'credentials' => ['access_token' => 'tok'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true]));
        $this->actingAs($t['admin'])->postJson('/api/v1/ad-connections/linkedin/leads', ['account_id' => '5001'])->assertOk();
        app('auth')->forgetGuards();

        return Integration::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->where('provider', 'linkedin')->sole();
    }

    private function liElement(string $id, string $phone): array
    {
        return [
            'id' => $id, 'submittedAt' => now()->subDays(3)->getTimestampMs(), 'leadType' => 'SPONSORED',
            'versionedLeadGenFormUrn' => 'urn:li:versionedLeadGenForm:(urn:li:leadGenForm:3162,1)',
            'formResponse' => ['answers' => [
                ['questionId' => 11, 'answerDetails' => ['textQuestionAnswer' => ['answer' => 'Nora']]],
                ['questionId' => 12, 'answerDetails' => ['textQuestionAnswer' => ['answer' => $phone]]],
            ]],
        ];
    }

    private function fakeLinkedIn(): void
    {
        Http::fake([
            'api.linkedin.com/rest/leadForms/*' => Http::response(['questions' => [['questionId' => 11, 'predefinedField' => 'FIRST_NAME'], ['questionId' => 12, 'predefinedField' => 'PHONE_NUMBER']]]),
            'api.linkedin.com/rest/leadFormResponses*' => Http::response(['elements' => array_map(fn ($p, $i) => $this->liElement('r'.$i, $p), self::FIVE, array_keys(self::FIVE))]),
        ]);
    }

    private function xConnect(array $t, string $tag): Integration
    {
        $this->asTenant($t['tenant'], fn () => AdConnection::create([
            'platform' => 'x', 'credentials' => ['consumer_key' => "ck-$tag", 'consumer_secret' => "cs-$tag", 'access_token' => "at-$tag", 'access_token_secret' => "ats-$tag"],
            'config' => [], 'mode' => 'live', 'is_active' => true,
        ]));
        $this->actingAs($t['admin'])->postJson('/api/v1/ad-connections/x/leads', ['account_id' => 'acct1'])->assertOk();
        app('auth')->forgetGuards();

        return Integration::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->where('provider', 'x')->sole();
    }

    public function test_x_brings_five_ways_of_one_number_as_one_customer_per_workspace(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'ads-api.x.com/12/accounts/acct1/lead_forms*' => Http::response(['data' => [['id' => 'f1']]]),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports/job9/download*' => Http::response(array_map(fn ($p) => ['FULL_NAME' => 'Huda', 'PHONE_NUMBER' => $p], self::FIVE)),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports/job9*' => Http::response(['data' => ['status' => 'COMPLETED']]),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports*' => Http::response(['data' => ['id' => 'job9']]),
        ]);
        foreach ([[$this->a, 'a'], [$this->b, 'b']] as [$t, $tag]) {
            $i = $this->xConnect($t, $tag);
            $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $i->fresh()));
            $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $i->fresh()));
        }

        $this->assertSame(1, $this->leads($this->a));
        $this->assertSame(1, $this->leads($this->b));
    }

    public function test_meta_brings_five_ways_of_one_number_as_one_customer_per_workspace(): void
    {
        $rows = array_map(fn ($p, $i) => ['id' => 'm'.$i, 'field_data' => [['name' => 'full_name', 'values' => ['عميل']], ['name' => 'phone_number', 'values' => [$p]]]], self::FIVE, array_keys(self::FIVE));
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => $rows])]);
        $ia = $this->meta($this->a);
        $ib = $this->meta($this->b);

        $this->asTenant($this->a['tenant'], fn () => app(LeadPuller::class)->pull($this->a['tenant'], $ia));
        $this->asTenant($this->b['tenant'], fn () => app(LeadPuller::class)->pull($this->b['tenant'], $ib));

        $this->assertSame(1, $this->leads($this->a));
        $this->assertSame(1, $this->leads($this->b), 'the same number in another workspace is that workspace\'s own customer');
        $this->assertSame('+966512345678', Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->value('phone_normalized'));
    }

    public function test_linkedin_brings_five_ways_of_one_number_as_one_customer_and_its_history_is_read_by_date_once(): void
    {
        $ia = $this->linkedin($this->a);
        $this->linkedin($this->b);
        $this->fakeLinkedIn();
        $since = now()->subDays(30)->startOfDay();
        $catchup = fn () => $this->asTenant($this->a['tenant'], fn () => IntegrationCatchup::create(['integration_id' => $ia->id, 'since_at' => $since, 'status' => IntegrationCatchup::QUEUED]));

        $first = app(SourceCatchUp::class)->run($catchup());
        $second = app(SourceCatchUp::class)->run($catchup());

        $this->assertSame(IntegrationCatchup::DONE, $first->status);
        $this->assertSame(1, $first->created, 'five rows, one person');
        $this->assertSame(0, $second->created);
        $this->assertSame(1, $this->leads($this->a));
        $this->assertSame(0, $this->leads($this->b));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'leadFormResponses') && str_contains(urldecode($r->url()), 'submittedAtTimeRange=(start:'.($since->getTimestamp() * 1000)));
    }
}
