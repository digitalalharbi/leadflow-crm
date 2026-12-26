<?php

namespace Tests\Feature;

use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The person who calls a customer sees what the customer answered on the form, whatever the business asked.
 *
 * Tenant isolation: test_another_workspace_cannot_open_the_lead_or_its_answers.
 */
class LeadShowsItsFormAnswersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_lead_carries_the_workspaces_own_questions_and_the_answers(): void
    {
        $t = $this->provisionTenant('Answers Show A');
        $lead = $this->asTenant($t['tenant'], function () {
            $lead = Lead::create(['full_name' => 'عميل', 'phone' => '+966551110001', 'phone_normalized' => '+966551110001', 'status' => 'new']);
            $service = CustomField::create(['key' => 'service_type', 'label' => 'الخدمة', 'type' => 'select']);
            CustomFieldValue::create(['custom_field_id' => $service->id, 'lead_id' => $lead->id, 'value' => 'تقويم']);

            return $lead;
        });

        $fields = $this->actingAs($t['admin'])->getJson("/api/v1/leads/{$lead->uuid}")->assertOk()->json('data.lead.custom_fields');

        $this->assertSame([['key' => 'service_type', 'label' => 'الخدمة', 'type' => 'select', 'value' => 'تقويم']], $fields);
    }

    public function test_another_workspace_cannot_open_the_lead_or_its_answers(): void
    {
        $a = $this->provisionTenant('Answers Show B');
        $b = $this->provisionTenant('Answers Show C');
        $lead = $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone' => '+966551110002', 'phone_normalized' => '+966551110002', 'status' => 'new']));

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$lead->uuid}")->assertNotFound();
    }
}
