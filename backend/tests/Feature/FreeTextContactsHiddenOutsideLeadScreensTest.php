<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Free text about a person outside the lead screens: a phone number or e-mail typed into a task, a note or a lead's
 * name must not reach a role without the contact right (finance, marketing manager) through the tasks board, my day,
 * the dashboards, the inbox, notifications, the audit log or the lead export. A lead of a second workspace never shows.
 */
class FreeTextContactsHiddenOutsideLeadScreensTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '551239876';

    private const EMAIL = 'private.person@example.test';

    private const PATHS = [
        '/api/v1/tasks', '/api/v1/tasks/board', '/api/v1/my-day', '/api/v1/dashboard', '/api/v1/dashboard/command', '/api/v1/dashboard/manager',
        '/api/v1/dashboard/home', '/api/v1/inbox', '/api/v1/notifications', '/api/v1/audit', '/api/v1/email-messages', '/api/v1/follow-ups',
        '/api/v1/automation/history', '/api/v1/search',
    ];

    public function test_a_role_without_contacts_gets_no_number_or_address_from_any_of_these_screens(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Free Text A');
        $b = $this->provisionTenant('Free Text B');

        $lead = $this->asTenant($a['tenant'], function () use ($a) {
            $lead = Lead::create(['full_name' => 'Caller 0'.self::PHONE, 'phone' => '0'.self::PHONE, 'phone_normalized' => '+966'.self::PHONE, 'email' => self::EMAIL, 'status' => 'new']);
            LeadActivity::create(['lead_id' => $lead->id, 'user_id' => $a['admin']->id, 'type' => ActivityType::NoteAdded, 'description' => 'call 0'.self::PHONE.' or '.self::EMAIL]);
            Task::create(['lead_id' => $lead->id, 'created_by' => $a['admin']->id, 'assigned_to' => $a['admin']->id, 'title' => 'Call 0'.self::PHONE, 'notes' => 'mail '.self::EMAIL, 'status' => 'open', 'due_at' => now()]);

            return $lead;
        });
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']));
        app(AuditLogger::class)->log('lead.updated', $a['admin'], $lead, ['name' => 'Caller 0'.self::PHONE, 'note' => self::EMAIL]);

        $reached = 0;

        foreach (['finance', 'marketing_manager'] as $role) {
            $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);

            // A real notification row in this test workspace, its text carrying the number and the address, as a "new lead" alert does.
            $note = new DatabaseNotification;
            $note->forceFill([
                'id' => (string) Str::uuid(), 'type' => 'App\\Notifications\\NewLeadAlert', 'tenant_id' => $a['tenant']->id,
                'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->getKey(),
                'data' => ['kind' => 'lead_new', 'title' => 'New lead 0'.self::PHONE, 'body' => 'Contact '.self::EMAIL.' or 0'.self::PHONE, 'lead_name' => 'Caller 0'.self::PHONE],
            ])->save();
            $shown = $this->actingAs($user)->getJson('/api/v1/notifications')->assertOk();
            $this->assertNotEmpty($shown->json('data.notifications'), "{$role}: the planted notification must be listed, or the test proves nothing");
            $this->assertStringContainsString('•••', (string) $shown->json('data.notifications.0.data.body'), "{$role}: the notification is listed with its number blanked, not dropped or untouched");

            foreach (self::PATHS as $path) {
                $this->app['auth']->forgetGuards();
                $res = $this->actingAs($user)->getJson($path);

                if ($res->getStatusCode() !== 200) {
                    continue;
                }

                $reached++;
                $body = $res->getContent();
                $this->assertStringNotContainsString(self::PHONE, $body, "{$role} {$path}: a phone number");
                $this->assertStringNotContainsString('private.person', $body, "{$role} {$path}: an e-mail");
                $this->assertStringNotContainsString('OTHER-WORKSPACE-LEAD', $body, "{$role} {$path}: another workspace");
            }
        }

        $this->assertGreaterThan(15, $reached, 'the roles must actually reach most of these screens, or the test proves nothing');
    }
}
