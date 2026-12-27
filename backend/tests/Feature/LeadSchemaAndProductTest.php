<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Enums\IntegrationProvider;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\Lead;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The raw record carries the version of its shape, and a lead carries the product it asked about only when somebody said so.
 *
 * Tenant isolation: test_another_workspace_neither_sees_the_lead_nor_its_product.
 */
class LeadSchemaAndProductTest extends TestCase
{
    use RefreshDatabase;

    private function ingest(array $t, array $data): Lead
    {
        Event::fake([LeadCreated::class, LeadSignal::class]);
        $result = app(LeadIngestionService::class)->ingest($t['tenant'], IncomingLead::fromArray(IntegrationProvider::GenericWebhook, $data));

        return $this->asTenant($t['tenant'], fn () => Lead::findOrFail($result->lead->id));
    }

    public function test_a_new_lead_is_stamped_with_the_schema_and_an_old_row_reads_one_without_being_rewritten(): void
    {
        $t = $this->provisionTenant('Schema A');
        $lead = $this->ingest($t, ['full_name' => 'عميل', 'phone' => '0551230101', 'campaign_name' => 'x']);
        $this->assertSame(IncomingLead::PAYLOAD_SCHEMA, $lead->payload_schema);

        $oldId = DB::table('leads')->insertGetId(['tenant_id' => $t['tenant']->id, 'uuid' => (string) Str::uuid(), 'full_name' => 'قديم', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, (int) DB::table('leads')->where('id', $oldId)->value('payload_schema'), 'the column default documents the pre-versioning shape');
    }

    public function test_the_product_is_what_the_source_named_and_absent_stays_null_never_guessed(): void
    {
        $t = $this->provisionTenant('Product A');
        $said = $this->ingest($t, ['full_name' => 'عميل', 'phone' => '0551230102', 'product_id' => '  فيلا-12  ']);
        $silent = $this->ingest($t, ['full_name' => 'عميل ثان', 'phone' => '0551230103', 'campaign_name' => 'فيلا']);

        $this->assertSame('فيلا-12', $said->product_id);
        $this->assertNull($silent->product_id, 'not taken from the campaign name');

        // The returning customer fills a blank product but never replaces one that is there.
        $this->assertSame('شقة-3', $this->ingest($t, ['full_name' => 'عميل ثان', 'phone' => '0551230103', 'product_id' => 'شقة-3'])->product_id);
        $this->assertSame('شقة-3', $this->ingest($t, ['full_name' => 'عميل ثان', 'phone' => '0551230103', 'product_id' => 'أرض-1'])->product_id);
    }

    public function test_another_workspace_neither_sees_the_lead_nor_its_product(): void
    {
        $a = $this->provisionTenant('Product B1');
        $b = $this->provisionTenant('Product B2');
        $mine = $this->ingest($a, ['full_name' => 'عميل', 'phone' => '0551230104', 'product_id' => 'منتج-س']);
        $this->ingest($b, ['full_name' => 'عميل', 'phone' => '0551230105', 'product_id' => 'منتج-س']);

        $this->assertSame('منتج-س', $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$mine->uuid}")->assertOk()->json('data.lead.product_id'));
        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$mine->uuid}")->assertNotFound()->assertJsonMissing(['product_id' => 'منتج-س']);
        $this->assertSame(1, $this->actingAs($a['admin'])->getJson('/api/v1/leads?per_page=50')->json('meta.total'));
    }
}
