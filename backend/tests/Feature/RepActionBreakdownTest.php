<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** What the team did, counted once per lead per action type; every row is the length of the list it opens. */
class RepActionBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $types): void
    {
        $this->asTenant($t['tenant'], function () use ($types) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665531'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);

            foreach ($types as $type) {
                DB::table('lead_activities')->insert(['uuid' => (string) Str::uuid(), 'tenant_id' => $lead->tenant_id, 'lead_id' => $lead->id, 'type' => $type, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    public function test_rep_list_is_own_leads_and_breakdown_is_closed_to_rep_and_empty_for_viewer(): void
    {
        $a = $this->provisionTenant('Rep Action D');
        $rep = $this->makeUser($a['tenant'], Role::Sales);
        $viewer = $this->makeUser($a['tenant'], Role::ClientViewer);
        $this->lead($a, ['called']);
        $this->lead($a, ['called', 'whatsapp_sent']);
        $this->lead($a, []);
        $this->asTenant($a['tenant'], fn () => Lead::query()->orderBy('id')->limit(2)->get()->each(fn ($l) => DB::table('leads')->where('id', $l->id)->update(['assigned_to' => $rep->id])));

        // The breakdown needs analytics.view, which a sales rep does not hold: closed on the server, not hidden.
        $this->actingAs($rep)->getJson('/api/v1/analytics/breakdown?dimension=rep_action')->assertForbidden();

        // The list the rows open is still role-scoped: the rep gets only their own two leads, never the third.
        $this->assertSame(2, $this->actingAs($rep)->getJson('/api/v1/leads?view=rep_called&per_page=100')->assertOk()->json('meta.total'));
        $this->assertSame(1, $this->actingAs($rep)->getJson('/api/v1/leads?view=rep_whatsapped&per_page=100')->assertOk()->json('meta.total'));
        $this->assertSame(0, $this->actingAs($rep)->getJson('/api/v1/leads?view=rep_no_action&per_page=100')->assertOk()->json('meta.total'));
        $this->assertSame(1, $this->actingAs($a['admin'])->getJson('/api/v1/leads?view=rep_no_action&per_page=100')->assertOk()->json('meta.total'));

        $seen = $this->actingAs($viewer)->getJson('/api/v1/analytics/breakdown?dimension=rep_action')->assertOk()->json('data');
        $this->assertSame(0, $seen['total'], 'a client viewer holds analytics.view but sees none of the workspace leads (no project granted)');
        $this->assertSame([0, 0, 0], array_column($seen['rows'], 'count'));
    }

    public function test_each_row_equals_its_list_once_per_lead_and_the_other_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Rep Action A');
        $b = $this->provisionTenant('Rep Action B');
        $this->lead($a, ['called', 'called', 'called']);
        $this->lead($a, ['called', 'whatsapp_sent']);
        $this->lead($a, ['whatsapp_sent']);
        $this->lead($a, []);
        $this->lead($b, ['called']);
        $this->lead($b, ['called']);

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=rep_action')->assertOk()->json('data');
        $rows = collect($data['rows'])->keyBy('value');

        $this->assertSame(4, $data['total']);
        $this->assertSame(2, $rows['called']['count'], 'a lead called three times is one lead');
        $this->assertSame(2, $rows['whatsapp_sent']['count']);
        $this->assertSame(1, $rows['none']['count']);

        foreach ($data['rows'] as $row) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($row['count'], $list, "{$row['value']}: row {$row['count']}, list {$list}");
        }

        $empty = $this->provisionTenant('Rep Action C');
        $none = $this->actingAs($empty['admin'])->getJson('/api/v1/analytics/breakdown?dimension=rep_action')->assertOk()->json('data');
        $this->assertSame(0, $none['total']);
        $this->assertNull($none['rows'][0]['share'], 'no leads: share is absent, not 0');
    }
}
