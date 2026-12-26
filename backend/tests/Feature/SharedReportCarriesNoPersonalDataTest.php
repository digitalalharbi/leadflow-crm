<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A report link is read by someone with no account. Whatever the template, nothing that identifies a customer
 * (name, phone, email) is in the response by default, and another workspace's customers are never in it either.
 */
class SharedReportCarriesNoPersonalDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_template_exposes_a_customer_name_phone_or_email_and_never_another_workspaces(): void
    {
        $a = $this->provisionTenant('Pii A');
        $b = $this->provisionTenant('Pii B');

        $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'زبون-سري-ألفا', 'phone_normalized' => '+966551234567', 'email' => 'secret.alpha@customer.test', 'status' => 'won', 'deal_value_minor' => 100000, 'assigned_to' => $a['admin']->id]));
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'زبون-سري-بيتا', 'phone_normalized' => '+966559876543', 'email' => 'secret.beta@customer.test', 'status' => 'won', 'assigned_to' => $b['admin']->id]));

        foreach (array_keys(ReportTemplates::TEMPLATES) as $template) {
            $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => "تقرير {$template}", 'template' => $template])->assertCreated()->json('data.share');
            $body = json_encode($this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json(), JSON_UNESCAPED_UNICODE);

            foreach (['زبون-سري', '551234567', '559876543', 'secret.alpha', 'secret.beta', '@customer.test'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, "{$template} leaked {$needle}");
            }
        }
    }
}
