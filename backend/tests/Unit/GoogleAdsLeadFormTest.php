<?php

namespace Tests\Unit;

use App\Services\Integrations\Providers\GoogleAdsLeadProvider;
use Tests\TestCase;

/** A real Google lead-form delivery (`user_column_data`) becomes a lead with its name, phone, email and campaign. */
class GoogleAdsLeadFormTest extends TestCase
{
    private function delivery(): array
    {
        return [
            'lead_id' => 'g-1', 'campaign_id' => '77', 'adgroup_id' => '88', 'creative_id' => '99', 'form_id' => '55', 'gcl_id' => 'CLICK-ID',
            'user_column_data' => [
                ['column_id' => 'FULL_NAME', 'column_name' => 'Full Name', 'string_value' => 'عميل تجريبي'],
                ['column_id' => 'PHONE_NUMBER', 'column_name' => 'User Phone', 'string_value' => '٠٥١٢٣٤٥٦٧٨'],
                ['column_id' => 'EMAIL', 'column_name' => 'User Email', 'string_value' => 'x@example.test'],
                ['column_id' => 'CITY', 'column_name' => 'City', 'string_value' => 'الرياض'],
                ['column_id' => 'EMPTY', 'column_name' => 'Empty', 'string_value' => ' '],
            ],
        ];
    }

    public function test_standard_columns_become_the_leads_own_fields(): void
    {
        $lead = (new GoogleAdsLeadProvider)->toIncomingLead($this->delivery());

        $this->assertSame('عميل تجريبي', $lead->fullName);
        $this->assertSame('٠٥١٢٣٤٥٦٧٨', $lead->phone);
        $this->assertSame('x@example.test', $lead->email);
        $this->assertSame('g-1', $lead->providerLeadId);
        $this->assertSame('77', $lead->campaignId);
        $this->assertSame('88', $lead->adsetId);
        $this->assertSame('55', $lead->formId);
        $this->assertSame('99', $lead->adId);
    }

    public function test_the_click_id_never_replaces_the_source(): void
    {
        $lead = (new GoogleAdsLeadProvider)->toIncomingLead($this->delivery());

        $this->assertNotSame('CLICK-ID', $lead->source);
    }
}
