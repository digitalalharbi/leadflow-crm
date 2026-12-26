<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\Role;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadMessage;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A marketing manager reads the marketing side of the leads of their projects, and nothing that
 * reaches or describes the person. Held by the server, whatever the screen shows.
 */
class MarketingManagerLeadPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const DIGITS = '551239876';

    private const EMAIL = 'private.person@example.test';

    private const SECRETS = ['PRIVATE-CONSENT', 'PRIVATE-QUALIFICATION', 'PRIVATE-LOST', 'PRIVATE-CUSTOM', 'PRIVATE-CALL'];

    private array $t;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Privacy Co');

        $this->lead = $this->asTenant($this->t['tenant'], function () {
            $project = Project::create(['name' => 'Privacy Project']);
            $lead = Lead::create([
                'full_name' => 'Caller 0'.self::DIGITS, 'phone' => '0'.self::DIGITS, 'phone_normalized' => '+966'.self::DIGITS,
                'email' => self::EMAIL, 'project_id' => $project->id, 'status' => 'contacted', 'campaign_name' => 'Spring Campaign',
            ]);
            $lead->forceFill([
                'consent_note' => 'PRIVATE-CONSENT', 'qualification_note' => 'PRIVATE-QUALIFICATION',
                'lost_note' => 'PRIVATE-LOST',
            ])->save();

            $field = CustomField::create(['key' => 'story', 'label' => 'Story', 'type' => 'text']);
            CustomFieldValue::create(['custom_field_id' => $field->id, 'lead_id' => $lead->id, 'value' => 'PRIVATE-CUSTOM']);

            LeadActivity::create(['lead_id' => $lead->id, 'type' => ActivityType::Called, 'description' => 'PRIVATE-CALL '.self::EMAIL]);
            LeadMessage::create(['lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'provider' => 'wsla', 'message_type' => 'text', 'body' => 'PRIVATE-CALL from me', 'status' => 'received']);
            LeadActivity::create(['lead_id' => $lead->id, 'type' => ActivityType::Lost, 'description' => 'PRIVATE-LOST reason']);
            LeadActivity::create(['lead_id' => $lead->id, 'type' => ActivityType::Updated, 'description' => 'reach on +966 55 123 9876 or '.self::EMAIL]);

            return $lead;
        });
    }

    public function test_the_marketing_data_is_readable_and_the_person_is_not(): void
    {
        $marketing = $this->makeUser($this->t['tenant'], Role::MarketingManager);
        $uuid = $this->lead->uuid;

        foreach (['/leads', "/leads/{$uuid}", "/leads/{$uuid}/journey"] as $path) {
            $this->actingAs($marketing)->getJson("/api/v1{$path}")->assertOk();
        }

        $this->actingAs($marketing)->getJson("/api/v1/leads/{$uuid}")->assertJsonPath('data.lead.campaign_name', 'Spring Campaign');

        $paths = ['/leads', "/leads/{$uuid}", "/leads/{$uuid}/journey", "/leads/{$uuid}/workspace", "/leads/{$uuid}/answers",
            "/leads/{$uuid}/attribution", "/leads/{$uuid}/duplicates", "/leads/{$uuid}/same-number", '/search?q=Caller', '/inbox', '/pipeline'];

        foreach ($paths as $path) {
            $response = $this->actingAs($marketing)->getJson("/api/v1{$path}");
            $this->assertNothingPrivate((string) $response->getContent(), $path);
        }
    }

    public function test_the_export_carries_no_contact(): void
    {
        $marketing = $this->makeUser($this->t['tenant'], Role::MarketingManager);

        $response = $this->actingAs($marketing)->get('/api/v1/leads/export')->assertOk();

        $this->assertNothingPrivate((string) $response->streamedContent(), 'export');
    }

    public function test_the_marketing_manager_cannot_change_or_remove_a_lead(): void
    {
        $marketing = $this->makeUser($this->t['tenant'], Role::MarketingManager);
        $uuid = $this->lead->uuid;

        $this->actingAs($marketing)->patchJson("/api/v1/leads/{$uuid}", ['full_name' => 'x'])->assertForbidden();
        $this->actingAs($marketing)->postJson("/api/v1/leads/{$uuid}/notes", ['body' => 'x'])->assertForbidden();
        $this->actingAs($marketing)->deleteJson("/api/v1/leads/{$uuid}")->assertForbidden();
    }

    public function test_another_workspace_sees_nothing_of_it(): void
    {
        $other = $this->provisionTenant('Other Co');
        $marketing = $this->makeUser($other['tenant'], Role::MarketingManager);
        $uuid = $this->lead->uuid;

        foreach (["/leads/{$uuid}", "/leads/{$uuid}/journey", "/leads/{$uuid}/workspace"] as $path) {
            $this->actingAs($marketing)->getJson("/api/v1{$path}")->assertNotFound();
        }
    }

    public function test_those_who_work_the_lead_still_see_the_person(): void
    {
        $this->actingAs($this->t['admin'])->getJson("/api/v1/leads/{$this->lead->uuid}")
            ->assertOk()
            ->assertJsonPath('data.lead.email', self::EMAIL)
            ->assertJsonPath('data.lead.consent_note', 'PRIVATE-CONSENT');
    }

    private function assertNothingPrivate(string $body, string $where): void
    {
        foreach ([self::DIGITS, '55 123 9876', self::EMAIL, ...self::SECRETS] as $needle) {
            $this->assertStringNotContainsString($needle, $body, "{$where} leaked {$needle}");
        }
    }
}
