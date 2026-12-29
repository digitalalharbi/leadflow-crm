<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The journey's «وصل» and «وصلنا لهم» start at the workspace's own midnight, and each opens the list with the same start, so the number
 * is the length of the list. A lead one minute either side of that midnight proves it; another workspace is in neither.
 */
class JourneyWindowOpensItsListTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_arrived_and_reached_equal_their_lists_at_the_workspace_midnight_and_ignore_the_other_workspace(): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');
        $a = $this->provisionTenant('Window A');
        $b = $this->provisionTenant('Window B');
        $a['tenant']->settings->forceFill(['timezone' => 'Asia/Riyadh'])->save();

        // days=1 from 13:00 Riyadh on the 20th starts on the 19th at 00:00 Riyadh = 18 Dec 21:00 UTC.
        $at = fn (string $utc) => $utc;
        $this->asTenant($a['tenant'], function () use ($a, $at) {
            foreach ([['2026-12-18 20:59:00', 'out'], ['2026-12-18 21:01:00', 'in'], ['2026-12-19 12:00:00', 'in2']] as $i => [$when, $tag]) {
                $lead = Lead::create(['full_name' => $tag, 'phone_normalized' => '+96650077000'.$i, 'status' => 'new']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => $at($when)]);
                DB::table('lead_messages')->insert([
                    'tenant_id' => $a['tenant']->id, 'lead_id' => $lead->id, 'uuid' => (string) Str::uuid(), 'direction' => 'outbound', 'channel' => 'whatsapp',
                    'provider' => 'mock', 'message_type' => 'text', 'body' => 'x', 'status' => 'sent', 'created_at' => $when, 'updated_at' => $when,
                ]);
            }
        });
        $this->asTenant($b['tenant'], function () use ($b) {
            $lead = Lead::create(['full_name' => 'other', 'phone_normalized' => '+966500770099', 'status' => 'new']);
            DB::table('lead_messages')->insert([
                'tenant_id' => $b['tenant']->id, 'lead_id' => $lead->id, 'uuid' => (string) Str::uuid(), 'direction' => 'outbound', 'channel' => 'whatsapp',
                'provider' => 'mock', 'message_type' => 'text', 'body' => 'x', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $journey = $this->actingAs($a['admin'])->getJson('/api/v1/dashboard/journey?days=1')->assertOk()->json('data');
        $steps = collect($journey['steps'])->keyBy('key');

        $this->assertSame('2026-12-19', $journey['from']);
        $this->assertSame(2, $steps['arrived']['count'], 'a lead a minute before the workspace midnight is outside');
        $this->assertSame(2, $steps['reached']['count']);

        foreach (['arrived', 'reached'] as $key) {
            $list = (int) $this->actingAs($a['admin'])->getJson("/api/v1/leads?{$key}_from={$journey['from']}&per_page=100")->assertOk()->json('meta.total');
            $this->assertSame($steps[$key]['count'], $list, "{$key} is not its list");
            $this->assertSame(1, (int) $this->actingAs($b['admin'])->getJson("/api/v1/leads?{$key}_from={$journey['from']}&per_page=100")->json('meta.total'), 'B sees only its own');
        }
    }
}
