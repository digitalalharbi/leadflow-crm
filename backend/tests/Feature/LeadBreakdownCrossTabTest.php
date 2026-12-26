<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two columns at once (source against status): every cell is the length of the list its link opens, what falls outside the
 * shown columns is counted rather than dropped, and another workspace's leads are in none of it.
 */
class LeadBreakdownCrossTabTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, string $platform, string $status, int $count): void
    {
        $this->asTenant($t['tenant'], function () use ($platform, $status, $count) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665540'.self::uniqueDigits(5), 'status' => $status, 'platform' => $platform]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
        });
    }

    public function test_each_cell_is_the_length_of_its_list_and_another_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Cross A');
        $b = $this->provisionTenant('Cross B');
        $this->seedLeads($a, 'meta', 'new', 3);
        $this->seedLeads($a, 'meta', 'contacted', 2);
        $this->seedLeads($a, 'tiktok', 'new', 1);
        $this->seedLeads($a, 'tiktok', 'contacted', 4);
        $this->seedLeads($b, 'meta', 'new', 9);

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=platform&by=status')->assertOk()->json('data');

        $this->assertSame(10, $data['total'], "the workspace's own 10, not B's 9");
        $this->assertSame(0, $data['outside']);
        $cell = fn (string $row, string $col) => collect($data['cells'])->first(fn ($c) => $c['row'] === $row && $c['col'] === $col);
        $this->assertSame(3, $cell('meta', 'new')['count']);
        $this->assertSame(4, $cell('tiktok', 'contacted')['count']);
        $this->assertSame(10, array_sum(array_column($data['cells'], 'count')));

        foreach ($data['cells'] as $c) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$c['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($c['count'], $list, "{$c['row']} x {$c['col']}");
        }
    }

    public function test_an_unknown_repeated_or_field_dimension_is_refused(): void
    {
        $a = $this->provisionTenant('Cross C');
        $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=platform&by=platform')->assertUnprocessable();
        $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=platform&by=nonsense')->assertUnprocessable();
        $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=cf:rooms&by=status')->assertUnprocessable();
    }
}
