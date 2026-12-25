<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The email studio screen (`/emails`) is gated in the app by `automation.view`. Its reads and its previews must answer
 * whoever may open it, and must not answer more than that: a preview names a lead only if that person may see the lead,
 * and writing, sending and approving still need what they always did.
 *
 * Tenant isolation: `test_another_workspaces_lead_cannot_be_previewed_with` names workspace A's lead from workspace B.
 */
class EmailStudioPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private const DRAFT = ['subject' => 'أهلاً {{name}}', 'body' => 'مرحباً {{name}}'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Studio A');
        $this->b = $this->provisionTenant('Studio B');
    }

    private function lead(array $t, ?User $owner = null): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create([
            'full_name' => 'عميل الاستوديو', 'email' => 'c'.self::uniqueDigits(5).'@customer.test', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
            'status' => 'new', 'assigned_to' => $owner?->id,
        ]));
    }

    private function holder(array $grants): User
    {
        $id = $this->actingAs($this->a['admin'])->postJson('/api/v1/access/roles', ['name' => 'استوديو فقط', 'base_role' => 'marketing_manager', 'grants' => $grants])->assertCreated()->json('data.role.id');
        $user = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $id])->assertOk();

        return $user->fresh();
    }

    public function test_a_person_who_may_open_the_screen_may_read_it_and_preview_without_holding_leads(): void
    {
        $user = $this->holder(['automation' => ['view']]);

        $this->actingAs($user)->getJson('/api/v1/message-templates?channel=email')->assertOk();
        $this->actingAs($user)->getJson('/api/v1/message-campaigns')->assertOk();
        $this->actingAs($user)->postJson('/api/v1/message-templates/preview', self::DRAFT)->assertOk()->assertJsonPath('data.subject', 'أهلاً خالد');
        $this->actingAs($user)->postJson('/api/v1/message-templates/preview-text', ['body' => 'مرحباً {{name}}'])->assertOk();

        // What it did not give stays closed: the leads, writing a template and sending a test.
        $this->actingAs($user)->getJson('/api/v1/leads')->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-templates', ['name' => 'x', 'body' => 'y', 'channel' => 'email', 'subject' => 's'])->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-templates/test', self::DRAFT)->assertForbidden();
    }

    public function test_the_studio_permission_alone_never_returns_a_customers_name_or_address(): void
    {
        $user = $this->holder(['automation' => ['view']]);
        $lead = $this->lead($this->a);

        // The reads that name customers need the right to see leads, whatever the screen's own permission says.
        $this->actingAs($user)->getJson('/api/v1/email-messages')->assertForbidden();
        $this->actingAs($user)->getJson('/api/v1/messaging/delivery/leads?channel=email&group=opt_out')->assertForbidden();
        $this->actingAs($user)->getJson('/api/v1/leads')->assertForbidden();
        $this->actingAs($user)->getJson("/api/v1/leads/{$lead->uuid}")->assertForbidden();

        // A preview that names a lead fills the draft with that lead's facts: refused too, with or without the lead existing.
        $this->actingAs($user)->postJson('/api/v1/message-templates/preview', self::DRAFT + ['lead_uuid' => $lead->uuid])->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-templates/preview-text', ['body' => 'مرحباً {{name}}', 'lead_uuid' => $lead->uuid])->assertForbidden();

        // What it is allowed to read holds no customer's name, address or number.
        foreach (['/api/v1/message-campaigns', '/api/v1/messaging/delivery', '/api/v1/communications/centre', '/api/v1/communications/funnel?channel=email'] as $url) {
            $body = $this->actingAs($user)->getJson($url)->assertOk()->getContent();
            $this->assertStringNotContainsString($lead->email, $body);
            $this->assertStringNotContainsString('عميل الاستوديو', $body);
        }
    }

    public function test_without_the_screens_permission_the_studio_stays_closed(): void
    {
        $user = $this->holder(['dashboard' => ['view']]);

        $this->actingAs($user)->getJson('/api/v1/message-templates')->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-templates/preview', self::DRAFT)->assertForbidden();
    }

    public function test_a_rep_may_preview_a_draft_but_only_with_a_lead_they_may_see(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $mine = $this->lead($this->a, $rep);
        $others = $this->lead($this->a);

        $this->actingAs($rep)->postJson('/api/v1/message-templates/preview', self::DRAFT)->assertOk();
        $this->actingAs($rep)->postJson('/api/v1/message-templates/preview-text', ['body' => 'مرحباً {{name}}'])->assertOk();
        $this->actingAs($rep)->postJson('/api/v1/message-templates/preview', self::DRAFT + ['lead_uuid' => $mine->uuid])->assertOk();
        $this->assertContains($this->actingAs($rep)->postJson('/api/v1/message-templates/preview', self::DRAFT + ['lead_uuid' => $others->uuid])->status(), [403, 404]);
        $this->assertContains($this->actingAs($rep)->postJson('/api/v1/message-templates/preview-text', ['body' => '{{name}}', 'lead_uuid' => $others->uuid])->status(), [403, 404]);

        // Editing the words a company says to buyers is still a manager's.
        $this->actingAs($rep)->postJson('/api/v1/message-templates', ['name' => 'x', 'body' => 'y', 'channel' => 'email', 'subject' => 's'])->assertForbidden();
    }

    public function test_another_workspaces_lead_cannot_be_previewed_with(): void
    {
        $foreign = $this->lead($this->b);

        $status = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-templates/preview', self::DRAFT + ['lead_uuid' => $foreign->uuid])->status();
        $this->assertContains($status, [403, 404]);
    }
}
