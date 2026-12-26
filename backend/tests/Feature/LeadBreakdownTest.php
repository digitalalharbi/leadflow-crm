<?php

namespace Tests\Feature;

use App\Models\CustomField;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One breakdown for any dimension: a column or a workspace's own choice field. Every row's count is the total of the list its
 * link opens, and another workspace's leads, with the same field key, are in none of it.
 */
class LeadBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, array $values, string $platform = 'meta'): void
    {
        $this->asTenant($t['tenant'], function () use ($values, $platform) {
            $field = CustomField::query()->where('key', 'rooms')->first() ?? CustomField::create(['key' => 'rooms', 'label' => 'عدد الغرف', 'type' => 'select', 'options' => ['ثلاث غرف', 'غرفتين']]);

            foreach ($values as $value) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665530'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $platform]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);

                if ($value !== null) {
                    DB::table('custom_field_values')->insert(['tenant_id' => $lead->tenant_id, 'custom_field_id' => $field->id, 'lead_id' => $lead->id, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
    }

    public function test_every_row_count_is_the_total_of_the_list_its_link_opens_and_another_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Breakdown A');
        $b = $this->provisionTenant('Breakdown B');
        $this->seedLeads($a, ['ثلاث غرف', 'ثلاث غرف', 'ثلاث غرف', 'غرفتين', null, null]);
        $this->seedLeads($b, ['ثلاث غرف', 'ثلاث غرف', 'ثلاث غرف', 'ثلاث غرف'], 'tiktok');

        foreach (['cf:rooms', 'platform', 'status'] as $dimension) {
            $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension='.$dimension.'&date_from='.now()->subDays(7)->toDateString())->assertOk()->json('data');

            $this->assertSame(6, $data['total'], "{$dimension} total is the workspace's own 6 leads");

            foreach ($data['rows'] as $row) {
                if ($row['href'] === null) {
                    $this->assertNull($row['value'], 'only the no-value row has no link');

                    continue;
                }

                $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($row['count'], $list, "{$dimension} = {$row['value']}: the row says {$row['count']}, its list holds {$list}");
            }
        }

        $rooms = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=cf:rooms')->json('data.rows'));
        $this->assertSame(3, $rooms->firstWhere('value', 'ثلاث غرف')['count'], "the other workspace's 4 are not added");
        $this->assertSame(2, $rooms->firstWhere('value', null)['count']);
    }

    public function test_an_unknown_dimension_is_refused(): void
    {
        $a = $this->provisionTenant('Breakdown C');
        $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=phone')->assertStatus(422);
        $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=cf:nothing')->assertStatus(422);
    }
}
