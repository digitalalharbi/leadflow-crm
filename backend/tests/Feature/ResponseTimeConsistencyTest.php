<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "How fast do we answer" is one number: the median of first contact minus arrival, history imports left out.
 * The pipeline and leads boards no longer lead with the average that a few slow leads drag to hours while the
 * dashboard reads seconds.
 */
class ResponseTimeConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_pipeline_and_dashboard_report_the_same_median_and_the_average_stays_separate(): void
    {
        $t = $this->provisionTenant('Median Co');
        $created = now()->subDays(3);

        foreach ([10, 12, 36000] as $i => $seconds) {
            $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'contacted']));
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => $created, 'first_contact_at' => (clone $created)->addSeconds($seconds)]);
        }
        // An imported record never counts toward how fast the team answered.
        $old = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'قديم', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'contacted']));
        DB::table('leads')->where('id', $old->id)->update(['created_at' => $created, 'first_contact_at' => (clone $created)->addDays(2), 'history_imported_at' => now()]);

        $pipeline = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/overview')->assertOk()->json('data.health');
        $dashboard = $this->actingAs($t['admin'])->getJson('/api/v1/dashboard')->assertOk()->json('data.response_time');

        $this->assertSame(12, $pipeline['median_response_seconds']);
        $this->assertSame($dashboard['median_seconds'], $pipeline['median_response_seconds']);
        $this->assertGreaterThan(3600, $pipeline['avg_response_seconds']);
    }

    public function test_another_workspace_never_moves_the_median(): void
    {
        $a = $this->provisionTenant('Median A');
        $b = $this->provisionTenant('Median B');
        $lead = $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'contacted']));
        DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay(), 'first_contact_at' => now()->subDay()->addHours(9)]);

        $this->assertNull($this->actingAs($a['admin'])->getJson('/api/v1/pipeline/overview')->assertOk()->json('data.health.median_response_seconds'));
        $this->assertSame(32400, $this->actingAs($b['admin'])->getJson('/api/v1/pipeline/overview')->assertOk()->json('data.health.median_response_seconds'));
    }

    public function test_the_funnels_contacted_card_equals_the_list_it_opens_and_not_the_stage_list(): void
    {
        $t = $this->provisionTenant('Funnel Co');
        $make = function (string $status, bool $contacted) use ($t) {
            $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5)]));
            DB::table('leads')->where('id', $lead->id)->update(['status' => $status, 'first_contact_at' => $contacted ? now()->subDays(40) : null]);
        };
        // Reached, then moved on or closed: all "reached", only one of them sits in the contacted stage today.
        foreach (['contacted', 'qualified', 'negotiation', 'lost', 'won', 'appointment'] as $status) {
            $make($status, true);
        }
        $make('new', false);
        $make('new', false);

        $stages = collect($this->actingAs($t['admin'])->getJson('/api/v1/dashboard')->assertOk()->json('data.funnel'))->keyBy('key');
        $list = $this->actingAs($t['admin'])->getJson('/api/v1/leads?funnel=contacted')->assertOk()->json('meta.total');
        $stage = $this->actingAs($t['admin'])->getJson('/api/v1/leads?status[]=contacted')->assertOk()->json('meta.total');

        $this->assertSame(6, $stages['contacted']['count']);
        $this->assertSame($stages['contacted']['count'], $list);
        $this->assertSame(1, $stage);
    }

    public function test_the_funnel_filter_never_lists_another_workspace(): void
    {
        $a = $this->provisionTenant('Funnel A');
        $b = $this->provisionTenant('Funnel B');
        $lead = $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5)]));
        DB::table('leads')->where('id', $lead->id)->update(['status' => 'contacted', 'first_contact_at' => now()->subDay()]);

        $this->assertSame(0, $this->actingAs($a['admin'])->getJson('/api/v1/leads?funnel=contacted')->assertOk()->json('meta.total'));
    }
}
