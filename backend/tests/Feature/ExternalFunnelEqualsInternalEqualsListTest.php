<?php

namespace Tests\Feature;

use App\Domain\Analytics\KpiRegistry;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * For every funnel figure marked external-safe: the number a client reads on the shared report, the number the internal registry
 * shows and the length of the list that figure opens are the same, on varied data, and another workspace is in none of them.
 */
class ExternalFunnelEqualsInternalEqualsListTest extends TestCase
{
    use RefreshDatabase;

    /** The shared funnel's own keys and the registry step each one is. */
    private const STEP = ['qualified' => 'qualified', 'interested' => 'interested', 'visits' => 'visit', 'reservations' => 'reservation', 'won' => 'won'];

    private int $n = 0;

    private function make(array $t, string $status, array $raw = []): void
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'ع '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (46000000 + $this->n), 8, '0', STR_PAD_LEFT), 'status' => $status]));
        DB::table('leads')->where('id', $lead->id)->update($raw + ['created_at' => now()->subDay(), 'first_contact_at' => $status === 'new' ? null : now()->subDay()]);
    }

    public function test_each_external_safe_funnel_figure_is_the_same_outside_inside_and_in_its_list(): void
    {
        $a = $this->provisionTenant('Ext A');
        $b = $this->provisionTenant('Ext B');

        foreach (['new', 'new', 'contacted', 'qualified', 'qualified', 'appointment', 'negotiation', 'won', 'won', 'won', 'lost'] as $i => $status) {
            $this->make($a, $status, $i % 3 === 0 ? ['interest_level' => 'interested'] : []);
        }
        foreach (['won', 'won', 'qualified', 'appointment', 'new'] as $status) {
            $this->make($b, $status, ['interest_level' => 'hot']);
        }

        $from = now()->subDays(7)->toDateString();
        $layout = [['key' => 'funnel', 'on' => true]];
        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'تكافؤ', 'template' => 'executive', 'layout' => $layout, 'days' => 7])->assertCreated()->json('data.share');
        $external = collect($this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data.funnel'))->keyBy('key');
        $internal = collect($this->actingAs($a['admin'])->getJson('/api/v1/kpis')->assertOk()->json('data.kpis'))->where('kind', 'step')->keyBy('key');

        foreach (self::STEP as $shared => $step) {
            $this->assertTrue(KpiRegistry::EXTERNAL_SAFE[$step], "{$step} is offered outside");
            $list = $this->actingAs($a['admin'])->getJson("/api/v1/leads?funnel={$step}&date_from={$from}&per_page=100")->assertOk()->json('meta.total');

            $this->assertSame($external[$shared]['count'], $internal[$step]['count'], "{$step}: outside = inside");
            $this->assertSame($internal[$step]['count'], $list, "{$step}: inside = its list");
        }

        $this->assertSame(11, $external['leads']['count'], "only this workspace's 11, not B's 5 added");
        $this->assertGreaterThan(0, $external['won']['count']);
    }
}
