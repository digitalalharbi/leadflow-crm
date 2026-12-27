<?php

namespace Tests\Feature;

use App\Domain\Integrations\SourceCoverage;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\PullFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a source delivered, refused and still holds, and the questions its forms asked: counted from what is kept, per workspace.
 * Nothing here calls a platform.
 */
class SourceCoverageTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Cover Alpha');
        $this->b = $this->provisionTenant('Cover Beta');
    }

    private function source(array $t, int $received, int $duplicates, array $payload = [], int $rejectedSignatures = 0): Integration
    {
        return $this->asTenant($t['tenant'], function () use ($received, $duplicates, $payload, $rejectedSignatures) {
            $integration = Integration::create([
                'provider' => IntegrationProvider::Meta, 'name' => 'Meta', 'status' => Integration::CONNECTED, 'credentials' => ['access_token' => 'fake'], 'is_active' => true,
                'config' => $rejectedSignatures > 0 ? ['rejected_signatures' => ['count' => $rejectedSignatures, 'last_at' => now()->toIso8601String()]] : [],
            ]);

            for ($i = 0; $i < $received + $duplicates; $i++) {
                $lead = Lead::create(['full_name' => 'Lead '.$i, 'phone_normalized' => '+96650'.random_int(1000000, 9999999)]);
                LeadSourceEvent::create([
                    'lead_id' => $lead->id, 'provider' => 'meta', 'form_name' => 'Form A', 'provider_lead_id' => 'p'.$lead->id, 'was_duplicate' => $i >= $received,
                    'payload' => $payload + ['id' => 'x'.$i], 'received_at' => now()->subHours($i + 1),
                ]);
            }

            return $integration;
        });
    }

    private function row(array $t, string $path): array
    {
        return $this->actingAs($t['admin'])->getJson($path)->assertOk()->json('data');
    }

    public function test_the_numbers_are_the_registrations_kept_and_what_is_still_held_and_one_workspace_never_counts_anothers(): void
    {
        $integration = $this->source($this->a, 3, 2, rejectedSignatures: 4);
        $this->source($this->b, 7, 0);

        $this->asTenant($this->a['tenant'], function () use ($integration) {
            PullFailure::create(['integration_id' => $integration->id, 'row_key' => 'r1', 'error' => '400 bad', 'attempts' => 1, 'first_failed_at' => now(), 'last_failed_at' => now()]);
            PullFailure::create(['integration_id' => $integration->id, 'row_key' => 'r2', 'error' => '400 bad', 'attempts' => SourceCoverage::DEAD_AFTER, 'first_failed_at' => now()->subDay(), 'last_failed_at' => now()]);
        });

        $a = collect($this->row($this->a, '/api/v1/integrations/hub/coverage?channel=meta')['coverage'])->firstWhere('channel', 'meta');
        $this->assertSame(3, $a['received']);
        $this->assertSame(2, $a['duplicates']);
        $this->assertSame(4, $a['rejected']);
        $this->assertSame(2, $a['failed']);
        $this->assertSame(1, $a['dead']);
        $this->assertNotNull($a['last_event_at']);
        // The platform's own count needs real credentials: never invented.
        $this->assertNull($a['platform_count']);
        $this->assertSame('awaiting_credentials', $a['platform_count_reason']);

        $b = collect($this->row($this->b, '/api/v1/integrations/hub/coverage?channel=meta')['coverage'])->firstWhere('channel', 'meta');
        $this->assertSame(7, $b['received']);
        $this->assertSame(0, $b['duplicates']);
        $this->assertSame(0, $b['failed']);
        $this->assertSame(0, $b['rejected']);
    }

    /** Each number opens a list of exactly its length, and the other workspace's leads never enter either. */
    public function test_received_and_returning_numbers_equal_the_leads_listed_behind_them(): void
    {
        $this->source($this->a, 3, 2);
        $this->source($this->b, 5, 4);
        // A returning registration on a lead that already has a new one still counts that person once.
        $this->asTenant($this->a['tenant'], function () {
            // A lead that arrived new: an unordered first() could pick one that is already a returning person, and that is counted once.
            $lead = Lead::query()->whereIn('id', LeadSourceEvent::query()->where('was_duplicate', false)->select('lead_id'))->orderBy('id')->firstOrFail();
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'was_duplicate' => true, 'provider_lead_id' => 'again', 'payload' => [], 'received_at' => now()->subHour()]);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'was_duplicate' => true, 'provider_lead_id' => 'again2', 'payload' => [], 'received_at' => now()->subMinutes(30)]);
        });

        $row = $this->row($this->a, '/api/v1/integrations/hub/coverage?channel=meta')['coverage'][0];

        foreach (['received', 'duplicates'] as $kind) {
            $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?source_channel=meta&source_kind='.$kind.'&source_days='.$row['period_days'].'&per_page=100')->assertOk();
            $this->assertSame($row[$kind], (int) $list->json('meta.total'), $kind.' number and its list disagree');
        }

        $this->assertSame(3, $row['received']);
        $this->assertSame(3, $row['duplicates']);
    }

    public function test_the_questions_are_the_fields_as_the_platform_named_them_without_ids_or_tracking_and_never_another_workspaces(): void
    {
        $this->source($this->a, 2, 0, ['budget' => '500k', 'utm_source' => 'x', 'fbclid' => 'abc', 'phone' => '0500000000']);
        $this->source($this->b, 4, 0, ['secret_question' => 'only beta']);

        $fields = collect($this->row($this->a, '/api/v1/integrations/hub/questions?channel=meta')['questions']);

        $this->assertSame(['budget'], $fields->pluck('field')->all());
        $this->assertSame(2, $fields->first()['answered']);
        $this->assertSame('500k', $fields->first()['values'][0]['value']);
        $this->assertNotContains('secret_question', $fields->pluck('field')->all());
        $this->assertSame('Form A', $fields->first()['form']);
    }

    public function test_a_stranger_cannot_read_the_numbers_of_a_workspace(): void
    {
        $this->actingAs($this->a['admin']);
        $sales = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($sales)->getJson('/api/v1/integrations/hub/coverage')->assertForbidden();
        $this->actingAs($sales)->getJson('/api/v1/integrations/hub/questions?channel=meta')->assertForbidden();
    }

    public function test_a_lead_shows_each_registration_with_its_own_answers_and_no_other_workspace_can_open_it(): void
    {
        $lead = $this->asTenant($this->a['tenant'], function () {
            $lead = Lead::create(['full_name' => 'Returning', 'phone_normalized' => '+966501112233']);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'form_name' => 'Form A', 'provider_lead_id' => 'p1', 'was_duplicate' => false, 'payload' => ['budget' => '500k', 'phone' => '0501112233', 'fbclid' => 'z'], 'received_at' => now()->subDays(2)]);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'form_name' => 'Form B', 'provider_lead_id' => 'p2', 'was_duplicate' => true, 'payload' => ['budget' => '900k'], 'received_at' => now()->subDay()]);

            return $lead;
        });

        $rows = $this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/source-answers")->assertOk()->json('data.registrations');

        $this->assertCount(2, $rows);
        $this->assertSame('900k', $rows[0]['answers'][0]['value']);
        $this->assertTrue($rows[0]['was_duplicate']);
        $this->assertSame([['field' => 'budget', 'value' => '500k']], $rows[1]['answers']);

        $this->actingAs($this->b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/source-answers")->assertNotFound();
    }
}
