<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * What a lead export carries, per role that may export: only its own workspace's rows, never the private notes,
 * and a role without the contact right gets the rows with the phone, e-mail and name-as-number left empty.
 */
class ExportPersonalDataByRoleTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '551239876';

    private const EMAIL = 'private.person@example.test';

    private const OTHER = 'OTHER-WORKSPACE-LEAD';

    /** role => whether the file carries the phone and e-mail */
    private const CONTACTS = ['admin' => true, 'manager' => true, 'marketing_manager' => false, 'sales_manager' => true];

    public function test_a_lead_export_carries_what_the_role_may_read_and_only_its_workspace(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Export Data A');
        $b = $this->provisionTenant('Export Data B');

        $this->asTenant($a['tenant'], function () {
            $lead = Lead::create(['full_name' => 'Caller 0'.self::PHONE, 'phone' => '0'.self::PHONE, 'phone_normalized' => '+966'.self::PHONE, 'email' => self::EMAIL, 'status' => 'contacted']);
            $lead->forceFill(['consent_note' => 'PRIVATE-CONSENT', 'qualification_note' => 'PRIVATE-QUALIFICATION', 'lost_note' => 'PRIVATE-LOST'])->save();
        });
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => self::OTHER, 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'email' => 'other@example.test', 'status' => 'new']));

        $actual = [];

        foreach (array_keys(self::CONTACTS) as $role) {
            $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);
            $this->app['auth']->forgetGuards();
            $res = $this->actingAs($user)->get('/api/v1/leads/export');
            $res->assertOk();
            $csv = $res->streamedContent();

            $this->assertStringNotContainsString(self::OTHER, $csv, "{$role}: another workspace's row");
            $this->assertStringNotContainsString('501112233', $csv, "{$role}: another workspace's phone");
            foreach (['PRIVATE-CONSENT', 'PRIVATE-QUALIFICATION', 'PRIVATE-LOST'] as $secret) {
                $this->assertStringNotContainsString($secret, $csv, "{$role}: a private note");
            }
            $actual[$role] = str_contains($csv, self::PHONE) && str_contains($csv, self::EMAIL);
        }

        $this->assertSame(self::CONTACTS, $actual);
    }
}
