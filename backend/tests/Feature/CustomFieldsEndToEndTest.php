<?php

namespace Tests\Feature;

use App\Domain\Exports\LeadExportColumns;
use App\Enums\Role;
use App\Models\CustomField;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A workspace's own fields: shown on the lead, counted in the breakdown, carried into the lead export, and kept from a role
 * that reads none of what a person said about themselves. Another workspace's field with the same key is in none of it.
 */
class CustomFieldsEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private function seedFields(array $t, string $label, array $values): array
    {
        return $this->asTenant($t['tenant'], function () use ($label, $values) {
            $field = CustomField::create(['key' => 'rooms', 'label' => $label, 'type' => 'select', 'options' => ['ثلاث غرف', 'غرفتين']]);
            $ids = [];

            foreach ($values as $i => $value) {
                $lead = Lead::create(['full_name' => 'عميل '.$i, 'phone_normalized' => '+9665531'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                $ids[] = $lead->uuid;

                if ($value !== null) {
                    DB::table('custom_field_values')->insert(['tenant_id' => $lead->tenant_id, 'custom_field_id' => $field->id, 'lead_id' => $lead->id, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
                }
            }

            return $ids;
        });
    }

    public function test_the_answer_is_exported_beside_the_lead_and_an_absent_one_is_an_empty_cell(): void
    {
        $a = $this->provisionTenant('Fields A');
        $b = $this->provisionTenant('Fields B');
        $this->seedFields($a, 'عدد الغرف', ['ثلاث غرف', null]);
        $this->seedFields($b, 'حقل الشركة الثانية', ['غرفتين']);

        $csv = $this->actingAs($a['admin'])->get('/api/v1/leads/export')->streamedContent();
        $rows = array_map('str_getcsv', array_values(array_filter(preg_split('/\R/u', ltrim($csv, "\xEF\xBB\xBF")))));

        $this->assertSame('عدد الغرف', end($rows[0]), 'the field is the last heading');
        $this->assertStringNotContainsString('حقل الشركة الثانية', $csv, "the other workspace's field is not here");
        $this->assertCount(3, $rows, 'header and the workspace\'s two leads');

        $answers = array_map(fn ($r) => end($r), array_slice($rows, 1));
        sort($answers);
        $this->assertSame(['', 'ثلاث غرف'], $answers, 'the lead without an answer has an empty cell, not 0');
        $this->assertStringNotContainsString('غرفتين', $csv, "the other workspace's answer is not here");
    }

    public function test_the_lead_shows_it_and_a_marketing_manager_is_given_none_of_it(): void
    {
        $a = $this->provisionTenant('Fields C');
        [$uuid] = $this->seedFields($a, 'عدد الغرف', ['ثلاث غرف']);

        $shown = $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$uuid}")->assertOk()->json('data.lead.custom_fields');
        $this->assertSame('ثلاث غرف', $shown[0]['value']);

        $marketing = $this->makeUser($a['tenant'], Role::MarketingManager);
        $this->assertSame([], $this->asTenant($a['tenant'], fn () => LeadExportColumns::fieldsFor($marketing)), 'no field column in a marketing export');
        $this->assertCount(1, $this->asTenant($a['tenant'], fn () => LeadExportColumns::fieldsFor($a['admin'])));

        $res = $this->actingAs($marketing)->getJson("/api/v1/leads/{$uuid}");

        if ($res->status() === 200) {
            $this->assertEmpty($res->json('data.lead.custom_fields'), 'the answers are scrubbed on the way out');
        } else {
            $res->assertForbidden();
        }
    }

    public function test_another_workspace_cannot_open_the_lead_or_see_its_answer(): void
    {
        $a = $this->provisionTenant('Fields D');
        $b = $this->provisionTenant('Fields E');
        [$uuid] = $this->seedFields($a, 'عدد الغرف', ['ثلاث غرف']);

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$uuid}")->assertNotFound()->assertJsonMissing(['value' => 'ثلاث غرف']);
    }
}
