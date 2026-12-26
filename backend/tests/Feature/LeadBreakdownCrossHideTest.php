<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadBreakdown;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A cross-tab for a reader outside the workspace: no cell, row or column under the threshold, no list links, a small remainder withheld. */
class LeadBreakdownCrossHideTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, string $platform, string $status, int $count): void
    {
        $this->asTenant($t['tenant'], function () use ($platform, $status, $count) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665541'.self::uniqueDigits(5), 'status' => $status, 'platform' => $platform]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
        });
    }

    public function test_small_cells_rows_and_remainders_are_never_shown_outside(): void
    {
        $a = $this->provisionTenant('Hide A');
        $b = $this->provisionTenant('Hide B');
        $this->seedLeads($a, 'meta', 'new', 7);
        $this->seedLeads($a, 'meta', 'contacted', 6);
        $this->seedLeads($a, 'tiktok', 'new', 2);       // a small cell and a small row
        $this->seedLeads($a, 'snapchat', 'contacted', 1);
        $this->seedLeads($b, 'meta', 'new', 20);

        $this->asTenant($a['tenant'], function () use ($a) {
            $out = app(LeadBreakdown::class)->cross(Request::create('/x'), $a['admin'], 'platform', 'status', LeadBreakdown::HIDE_BELOW);

            $this->assertSame(16, $out['total']);
            $this->assertSame(['meta'], $out['rows']);
            $this->assertSame(13, array_sum(array_column($out['cells'], 'count')));

            foreach ($out['cells'] as $c) {
                $this->assertGreaterThanOrEqual(LeadBreakdown::HIDE_BELOW, $c['count']);
                $this->assertNull($c['href'], 'no list link outside the workspace');
            }

            $this->assertNull($out['outside'], 'a remainder of 3 is withheld, not shown');
        });
    }
}
