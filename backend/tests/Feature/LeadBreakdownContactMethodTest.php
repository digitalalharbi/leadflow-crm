<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Contact method" is what a rep did first, read from the activity log, not what the customer prefers. Each row's count is the
 * length of the list it opens, another workspace's activity is in none of it, and a shared report is never given it.
 */
class LeadBreakdownContactMethodTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, ?string $type, bool $byPerson = true): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $type, $byPerson) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665591'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
            if ($type !== null) {
                DB::table('lead_activities')->insert(['uuid' => (string) Str::uuid(), 'tenant_id' => $t['tenant']->id, 'lead_id' => $lead->id, 'user_id' => $byPerson ? $t['admin']->id : null, 'type' => $type, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    public function test_each_row_is_the_length_of_its_list_and_another_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Contact A');
        $b = $this->provisionTenant('Contact B');
        $this->lead($a, 'called');
        $this->lead($a, 'called');
        $this->lead($a, 'whatsapp_sent');
        $this->lead($a, 'whatsapp_sent', false);
        $this->lead($a, null);
        foreach (range(1, 4) as $i) {
            $this->lead($b, 'email_sent');
        }

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=contact_method')->assertOk()->json('data');
        $this->assertSame(5, $data['total']);
        $rows = collect($data['rows']);
        $this->assertSame(2, $rows->firstWhere('value', 'called')['count']);
        $this->assertSame(1, $rows->firstWhere('value', 'whatsapp_sent')['count'], 'an automatic send is not a rep contacting');
        $this->assertSame(2, $rows->firstWhere('value', null)['count']);
        $this->assertNull($rows->firstWhere('value', 'email_sent'), "the other workspace's email is not here");

        foreach ($rows as $row) {
            if ($row['href'] === null) {
                continue;
            }
            $this->assertSame($row['count'], $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total'));
        }
    }

    public function test_a_shared_report_cannot_ask_for_it(): void
    {
        $a = $this->provisionTenant('Contact C');
        $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'executive', 'layout' => [['key' => 'breakdown', 'on' => true]], 'days' => 7, 'filters' => ['dimension' => 'contact_method']])->assertUnprocessable();
    }
}
