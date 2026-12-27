<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadBreakdown;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadQueryBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Country, region, city and how the place was learned, as breakdown dimensions and list filters. Each row is the length of its list,
 * another workspace is in none of it, a lead with no place is one row with no link, and a reader outside the workspace is never shown
 * a group under the threshold. The columns belong to the lead capture work; here they are added to the test database only when absent.
 */
class LeadBreakdownGeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('leads', function ($t) {
            foreach (['country' => 2, 'region' => 120, 'city' => 120, 'geo_source' => 40, 'geo_precision' => 20] as $c => $len) {
                if (! Schema::hasColumn('leads', $c)) {
                    $t->string($c, $len)->nullable();
                }
            }
        });
    }

    /** @param  list<array{0:?string,1:?string,2:?string}>  $places */
    private function seedPlaces(array $t, array $places): void
    {
        $this->asTenant($t['tenant'], function () use ($places) {
            foreach ($places as [$country, $region, $city]) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665540'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay(), 'country' => $country, 'region' => $region, 'city' => $city, 'geo_source' => $country ? 'stated_form' : null, 'geo_precision' => $city ? 'city' : ($country ? 'country' : null)]);
            }
        });
    }

    public function test_each_row_is_the_length_of_its_list_and_another_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Geo A');
        $b = $this->provisionTenant('Geo B');
        $this->seedPlaces($a, [['SA', 'Riyadh', 'Riyadh'], ['SA', 'Riyadh', 'Riyadh'], ['SA', 'Makkah', 'Jeddah'], ['AE', 'Dubai', 'Dubai'], [null, null, null]]);
        $this->seedPlaces($b, array_fill(0, 7, ['SA', 'Riyadh', 'Riyadh']));

        foreach (['country', 'region', 'city', 'geo_source', 'geo_precision'] as $dimension) {
            $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension='.$dimension)->assertOk()->json('data');
            $this->assertSame(5, $data['total'], "{$dimension}: only this workspace's 5");

            foreach ($data['rows'] as $row) {
                if ($row['href'] === null) {
                    $this->assertNull($row['value'], 'only the no-place row has no link');

                    continue;
                }

                $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($row['count'], $list, "{$dimension} = {$row['value']}");
            }
        }

        $country = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=country')->json('data.rows'));
        $this->assertSame(3, $country->firstWhere('value', 'SA')['count']);
        $this->assertSame(1, $country->firstWhere('value', null)['count'], 'no place is counted, not hidden and not zero');
    }

    public function test_a_reader_outside_the_workspace_never_sees_a_group_under_the_threshold(): void
    {
        $a = $this->provisionTenant('Geo C');
        $this->seedPlaces($a, array_merge(array_fill(0, 6, ['SA', 'Riyadh', 'Riyadh']), [['AE', 'Dubai', 'Dubai'], ['AE', 'Dubai', 'Dubai'], ['QA', 'Doha', 'Doha']]));

        $this->asTenant($a['tenant'], function () use ($a) {
            /** @var User $user */
            $user = $a['admin'];
            $query = app(LeadQueryBuilder::class)->build(Request::create('/x'), $user);
            $out = app(LeadBreakdown::class)->cut($query, 'city', null, LeadBreakdown::HIDE_BELOW);

            $this->assertSame(9, $out['total']);
            $values = collect($out['rows'])->pluck('value')->all();
            $this->assertNotContains('Dubai', $values);
            $this->assertNotContains('Doha', $values);
            $this->assertContains('__other', $values);

            foreach ($out['rows'] as $row) {
                $this->assertNull($row['href'], 'no list link outside the workspace');
                $this->assertTrue($row['count'] === null || $row['count'] >= LeadBreakdown::HIDE_BELOW, 'no shown count under the threshold');
            }
        });
    }
}
