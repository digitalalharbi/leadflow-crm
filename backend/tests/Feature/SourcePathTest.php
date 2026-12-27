<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What a branch became: every step's number is the length of the list it links to, money is absent without a recorded
 * value, and another workspace's leads on the same campaign id are in none of it.
 *
 * Tenant isolation: `test_every_step_equals_its_list_and_another_workspace_is_in_none`.
 */
class SourcePathTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $status, ?int $deal = null, string $campaign = 'C1'): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $status, $deal, $campaign) {
            $lead = Lead::create(['platform' => 'meta', 'campaign_id' => $campaign, 'full_name' => 'ع', 'phone_normalized' => '+9665064'.self::uniqueDigits(5), 'status' => $status, 'assigned_to' => $t['admin']->id]);
            DB::table('leads')->where('id', $lead->id)->update(['deal_value_minor' => $deal]);
        });
    }

    public function test_every_step_equals_its_list_and_another_workspace_is_in_none(): void
    {
        $a = $this->provisionTenant('Path A');
        $b = $this->provisionTenant('Path B');
        $this->lead($a, 'new');
        $this->lead($a, 'qualified');
        $this->lead($a, 'won', 100000);
        $this->lead($a, 'won', 50000);
        $this->lead($a, 'lost');
        $this->lead($a, 'won', 999900, 'C2');
        $this->lead($b, 'won', 7777700);
        $this->lead($b, 'new');

        $this->actingAs($a['admin']);
        $d = $this->getJson('/api/v1/ad-hierarchy/path?hier[source]=meta&hier[campaign]=C1')->assertOk()->json('data');
        $by = collect($d['steps'])->keyBy('key');

        $this->assertSame(5, $by['leads']['count']);
        $this->assertSame(3, $by['qualified']['count']);
        $this->assertSame(2, $by['won']['count']);
        $this->assertSame(1, $d['lost']['count']);
        $this->assertEquals(1500.0, $d['revenue']);
        $this->assertSame(0, $d['won_unpriced']);

        foreach ([...$d['steps'], $d['lost']] as $s) {
            $q = parse_url($s['href'], PHP_URL_QUERY);
            $this->assertSame($s['count'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'), ($s['key'] ?? 'lost').' is not its list');
        }
    }

    public function test_won_leads_without_a_value_make_revenue_absent_and_are_counted(): void
    {
        $a = $this->provisionTenant('Path C');
        $this->lead($a, 'won', null);

        $d = $this->actingAs($a['admin'])->getJson('/api/v1/ad-hierarchy/path?hier[source]=meta')->assertOk()->json('data');

        $this->assertNull($d['revenue']);
        $this->assertSame(1, $d['won_unpriced']);
    }
}
