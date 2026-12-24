<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Intake\IntakeLedger;
use App\Domain\Intake\PayloadRedactor;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\IntakeEvent;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\Project;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The intake ledger: what arrived is kept once, counted honestly, and never crosses a workspace.
 */
class IntakeLedgerTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        // Listeners are not what is under test, and a queued listener's event cannot be rebuilt on PHP 8.3 (CI runs 8.4).
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class]);
        $this->a = $this->provisionTenant('Ledger A');
        $this->b = $this->provisionTenant('Ledger B');
    }

    private function arrive(array $t, array $data, IntegrationProvider $provider = IntegrationProvider::Meta, array $raw = [])
    {
        return app(LeadIngestionService::class)->ingest($t['tenant'], IncomingLead::fromArray($provider, $data, $raw));
    }

    private function events(array $t)
    {
        return $this->asTenant($t['tenant'], fn () => IntakeEvent::query()->orderBy('id')->get());
    }

    public function test_a_provider_event_delivered_twice_is_one_row_seen_twice_and_one_lead(): void
    {
        $data = ['full_name' => 'نورة', 'phone' => '0559876543', 'provider_lead_id' => 'meta-evt-1', 'campaign_id' => 'c1', 'platform' => 'meta'];

        $this->arrive($this->a, $data);
        $this->arrive($this->a, $data);
        $this->arrive($this->a, $data);

        $rows = $this->events($this->a);
        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]->seen_count);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => Lead::count()));
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => LeadSourceEvent::where('was_duplicate', false)->count()));
        $this->assertSame('meta|lead_form|meta-evt-1', $rows[0]->dedupe_key);
    }

    public function test_the_same_id_in_another_channel_or_workspace_is_a_different_event(): void
    {
        $this->arrive($this->a, ['phone' => '0551111111', 'provider_lead_id' => 'x1', 'platform' => 'meta']);
        $this->arrive($this->a, ['phone' => '0552222222', 'provider_lead_id' => 'x1', 'platform' => 'tiktok'], IntegrationProvider::TikTok);
        $this->arrive($this->b, ['phone' => '0553333333', 'provider_lead_id' => 'x1', 'platform' => 'meta']);

        $this->assertCount(2, $this->events($this->a));
        $this->assertCount(1, $this->events($this->b));
    }

    public function test_an_event_with_no_provider_id_is_its_own_row_every_time(): void
    {
        $this->arrive($this->a, ['phone' => '0551111111'], IntegrationProvider::GenericWebhook);
        $this->arrive($this->a, ['phone' => '0551111111'], IntegrationProvider::GenericWebhook);

        $rows = $this->events($this->a);
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]->dedupe_key);
        $this->assertSame(IntakeEvent::RE_ENGAGED, $rows[1]->outcome);
    }

    public function test_a_rejection_is_kept_with_its_reason(): void
    {
        $result = $this->arrive($this->a, ['full_name' => 'بدون رقم'], IntegrationProvider::GenericWebhook);

        $this->assertFalse($result->wasAccepted());
        $row = $this->events($this->a)->first();
        $this->assertSame(IntakeEvent::REJECTED, $row->outcome);
        $this->assertNull($row->lead_id);
        $this->assertNotEmpty($row->outcome_reason);
    }

    public function test_a_platform_lead_no_project_claims_is_listed_unmapped(): void
    {
        $this->arrive($this->a, ['phone' => '0554444444', 'provider_lead_id' => 'f1', 'form_id' => 'form-9', 'platform' => 'meta']);

        $row = $this->events($this->a)->first();
        $this->assertSame(IntakeEvent::UNMAPPED, $row->outcome);
        $this->assertSame('no_project_mapping', $row->outcome_reason);
        $this->assertNotNull($row->lead_id);
        $this->assertSame('form-9', $row->external_form_id);
    }

    public function test_evidence_is_graded_and_a_claim_is_never_called_provider_evidence(): void
    {
        $this->arrive($this->a, ['phone' => '0551000001', 'provider_lead_id' => 'p1', 'campaign_id' => 'c', 'platform' => 'meta']);
        $this->arrive($this->a, ['phone' => '0551000002', 'utm_source' => 'snapchat', 'utm_campaign' => 'eid'], IntegrationProvider::GenericWebhook);
        $this->arrive($this->a, ['phone' => '0551000003'], IntegrationProvider::GenericWebhook);

        [$provider, $utm, $none] = $this->events($this->a)->all();
        $this->assertSame('provider', $provider->evidence_level);
        $this->assertSame('utm', $utm->evidence_level);
        $this->assertSame(['utm'], $utm->evidence);
        $this->assertSame('none', $none->evidence_level);
    }

    public function test_an_imported_enquiry_keeps_the_time_it_really_happened(): void
    {
        $then = now()->subDays(40)->startOfSecond();
        app(LeadIngestionService::class)->ingest($this->a['tenant'], IncomingLead::fromArray(IntegrationProvider::GoogleSheets, ['phone' => '0555555555']), $then);

        $row = $this->events($this->a)->first();
        $this->assertTrue($row->occurred_at->equalTo($then));
        $this->assertTrue($row->received_at->greaterThan($then));
    }

    public function test_the_stored_payload_hides_secrets_phones_and_emails(): void
    {
        $this->arrive($this->a, ['phone' => '0556666666', 'provider_lead_id' => 'r1', 'platform' => 'meta'], IntegrationProvider::Meta, [
            'phone_number' => '0556666666', 'email' => 'a@b.co', 'access_token' => 'abc', 'note' => 'call me on +966 55 666 6666 or ٠٥٥٦٦٦٦٦٦٦',
            'ad_id' => '120200000000000123', 'nested' => ['client_secret' => 's', 'mobile' => '0556666666'],
        ]);

        $json = json_encode($this->events($this->a)->first()->payload, JSON_UNESCAPED_UNICODE);
        foreach (['0556666666', 'a@b.co', 'abc', '666 6666', '٠٥٥٦٦٦٦٦٦٦', '"s"'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, $leak);
        }
        // A long numeric id is not a phone number.
        $this->assertStringContainsString('120200000000000123', $json);
    }

    public function test_an_oversized_payload_is_replaced_by_its_keys(): void
    {
        $out = PayloadRedactor::redact(array_fill_keys(array_map(fn ($i) => "k$i", range(1, 90)), str_repeat('x', 290)));

        $this->assertTrue($out['_truncated']);
        $this->assertLessThanOrEqual(60, count($out['_keys']));
    }

    public function test_a_failing_ledger_write_never_costs_the_lead(): void
    {
        $this->assertNull(app(IntakeLedger::class)->safely(fn () => throw new \RuntimeException('boom')));
    }

    public function test_payload_pruning_keeps_the_row_and_drops_the_body(): void
    {
        $this->arrive($this->a, ['phone' => '0557777777', 'provider_lead_id' => 'pp1', 'platform' => 'meta'], IntegrationProvider::Meta, ['note' => 'hello']);
        IntakeEvent::withoutGlobalScopes()->update(['retention_until' => now()->subDay()]);

        $this->artisan('leadflow:prune-payloads')->assertSuccessful();

        $row = IntakeEvent::withoutGlobalScopes()->first();
        $this->assertNull($row->payload);
        $this->assertNotNull($row->payload_purged_at);
        $this->assertSame('pp1', $row->external_event_id);
    }

    public function test_tenant_b_cannot_see_tenant_a_intake_through_the_api_or_the_model(): void
    {
        $this->arrive($this->a, ['phone' => '0558888888', 'provider_lead_id' => 'iso1', 'form_id' => 'secret-form', 'platform' => 'meta']);

        $this->assertCount(0, $this->events($this->b));
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => IntakeEvent::count()));

        Sanctum::actingAs($this->b['admin']);
        $this->getJson('/api/v1/tracking/intake?days=30')->assertOk()
            ->assertJsonPath('data.received', 0)->assertJsonPath('data.unmapped', [])
            ->assertJsonMissing(['form_id' => 'secret-form']);

        Sanctum::actingAs($this->a['admin']);
        $this->getJson('/api/v1/tracking/intake?days=30')->assertOk()
            ->assertJsonPath('data.received', 1)->assertJsonPath('data.unmapped.0.form_id', 'secret-form')
            ->assertJsonMissingPath('data.unmapped.0.payload');

        // A project of the other workspace is not found, even with a valid uuid.
        $foreign = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'Alpha']));
        $this->getJson('/api/v1/tracking/intake?project_id='.$foreign->uuid)->assertOk();
        Sanctum::actingAs($this->b['admin']);
        $this->getJson('/api/v1/tracking/intake?project_id='.$foreign->uuid)->assertNotFound();
    }

    public function test_a_sales_rep_without_the_tracking_right_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser($this->a['tenant'], Role::Sales));

        $this->getJson('/api/v1/tracking/intake')->assertForbidden();
    }
}
