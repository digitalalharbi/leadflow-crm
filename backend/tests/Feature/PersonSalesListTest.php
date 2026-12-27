<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The sales on a customer's page: every won opportunity of that person with its amount, date and owner. The manager sees all of
 * them, a rep only those of their own customers, and another workspace's sales never appear. The list needs no clock arithmetic.
 */
class PersonSalesListTest extends TestCase
{
    use RefreshDatabase;

    private function sale(array $t, Contact $contact, int $owner, ?int $minor, string $status = 'won'): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($contact, $owner, $minor, $status) {
            $project = Project::create(['name' => 'مشروع '.self::uniqueDigits(3)]);
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => $contact->phone_normalized, 'assigned_to' => $owner]);
            $extra = ['contact_id' => $contact->id, 'project_id' => $project->id] + ($status === 'won' ? ['status' => 'won', 'won_at' => '2026-12-01 10:00:00', 'first_contact_at' => '2026-11-20 10:00:00', 'deal_value_minor' => $minor] : ['status' => $status, 'first_contact_at' => '2026-11-20 10:00:00']);
            DB::table('leads')->where('id', $lead->id)->update($extra);

            return $lead->fresh();
        });
    }

    public function test_sales_list_has_the_rows_the_viewer_may_open_and_nothing_from_another_workspace(): void
    {
        $a = $this->provisionTenant('Sales A');
        $b = $this->provisionTenant('Sales B');
        $rep = $this->makeUser($a['tenant']);
        $contact = $this->asTenant($a['tenant'], fn () => Contact::create(['phone_normalized' => '+9665'.self::uniqueDigits(8), 'display_name' => 'عميل']));
        $mine = $this->sale($a, $contact, $rep->id, 90_000_000);
        $this->sale($a, $contact, $a['admin']->id, null);
        $this->sale($a, $contact, $rep->id, 1, 'contacted');
        $other = $this->asTenant($b['tenant'], fn () => Contact::create(['phone_normalized' => $contact->phone_normalized, 'display_name' => 'عميل']));
        $this->sale($b, $other, $b['admin']->id, 5);

        $this->actingAs($a['admin']);
        $rows = $this->getJson("/api/v1/leads/{$mine->uuid}/sales")->assertOk()->json('data.sales');
        $this->assertCount(2, $rows);
        $this->assertContains(900000, array_column($rows, 'amount'));
        $this->assertContains(null, array_column($rows, 'amount'));

        $this->actingAs($rep);
        $this->assertCount(1, $this->getJson("/api/v1/leads/{$mine->uuid}/sales")->assertOk()->json('data.sales'));
    }

    public function test_another_workspaces_lead_is_not_found(): void
    {
        $a = $this->provisionTenant('Sales C');
        $b = $this->provisionTenant('Sales D');
        $contact = $this->asTenant($b['tenant'], fn () => Contact::create(['phone_normalized' => '+9665'.self::uniqueDigits(8), 'display_name' => 'عميل']));
        $foreign = $this->sale($b, $contact, $b['admin']->id, 5);

        $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$foreign->uuid}/sales")->assertNotFound();
    }
}
