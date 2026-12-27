<?php

namespace Tests\Feature;

use App\Models\CustomField;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The breakdown section in a shared report: counts from the report's own leads, the period before beside each value (absent,
 * never zero), no list links for a public reader, and another workspace's leads in none of it.
 */
class SharedBreakdownSectionTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, array $values, int $daysAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($values, $daysAgo) {
            $field = CustomField::query()->where('key', 'rooms')->first() ?? CustomField::create(['key' => 'rooms', 'label' => 'الغرف', 'type' => 'select', 'options' => ['ثلاث غرف', 'غرفتين']]);

            foreach ($values as $value) {
                $lead = Lead::create(['full_name' => 'سري-اسم', 'phone_normalized' => '+9665540'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays($daysAgo)]);

                if ($value !== null) {
                    DB::table('custom_field_values')->insert(['tenant_id' => $lead->tenant_id, 'custom_field_id' => $field->id, 'lead_id' => $lead->id, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
    }

    private function link(array $t, array $extra = []): array
    {
        $layout = [['key' => 'breakdown', 'on' => true]];
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'تفصيل', 'template' => 'executive', 'layout' => $layout, 'days' => 7, 'compare' => true, 'filters' => ['dimension' => 'cf:rooms']] + $extra)->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
    }

    public function test_the_section_counts_the_reports_leads_with_the_period_before_and_nothing_of_another_workspace(): void
    {
        $a = $this->provisionTenant('Share Breakdown A');
        $b = $this->provisionTenant('Share Breakdown B');
        // Groups are five or more: a smaller group is never shown outside (SharedBreakdownHidesSmallGroupsTest).
        $this->seedLeads($a, [...array_fill(0, 10, 'ثلاث غرف'), ...array_fill(0, 6, 'غرفتين'), null], 2);
        $this->seedLeads($a, array_fill(0, 5, 'ثلاث غرف'), 10);
        $this->seedLeads($b, ['ثلاث غرف', 'ثلاث غرف', 'ثلاث غرف'], 2);

        $data = $this->link($a);
        $rows = collect($data['breakdown']['rows']);

        $this->assertSame(17, $data['breakdown']['total']);
        $this->assertSame(10, $rows->firstWhere('value', 'ثلاث غرف')['count']);
        $this->assertSame(5, $rows->firstWhere('value', 'ثلاث غرف')['previous']);
        $this->assertNull($rows->firstWhere('value', 'غرفتين')['previous'], 'nothing carried it a period earlier: absent, not zero');
        $this->assertSame(5, $data['breakdown']['previous_total']);

        $text = json_encode($data, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('سري-اسم', $text);
        $this->assertStringNotContainsString('"href":"/', $text, 'a public reader is given counts, not lists');
    }
}
