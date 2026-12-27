<?php

namespace Tests\Feature;

use App\Domain\Api\ApiKeys;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\ActionProposal;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Campaign;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The matrix: for each of the nine roles, what an AI client can do through its key is never more than what the key's
 * person can do on the screen; what reaches a customer or spends money only waits; and a second workspace is not there.
 */
class AnAiClientIsItsPersonMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = [Role::Admin, Role::Manager, Role::Sales, Role::MarketingManager, Role::SalesManager, Role::ProjectManager, Role::Finance, Role::ClientViewer, Role::BrokerViewer];

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Matrix A');
        $this->b = $this->provisionTenant('Matrix B');
    }

    private function person(Role $role): User
    {
        return $role === Role::Admin ? $this->a['admin'] : $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], $role));
    }

    private function keyOf(User $user): string
    {
        return $this->asTenant($this->a['tenant'], fn () => app(ApiKeys::class)->issue($user, 'AI '.$user->role->value, ['app:read', 'app:write'])['plain']);
    }

    private function tool(string $key, string $name, array $arguments = []): array
    {
        app('auth')->forgetGuards();
        $r = $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]])->assertOk();
        $text = json_decode((string) $r->json('result.content.0.text'), true);

        return ['error' => (bool) $r->json('result.isError') || $r->json('error') !== null, 'data' => $text];
    }

    private function allowed(array $reply): bool
    {
        return ! $reply['error'] && is_array($reply['data']) && ($reply['data']['status'] ?? 500) < 300;
    }

    public function test_for_every_role_the_ai_can_read_only_what_its_person_can_read(): void
    {
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => LeadStatus::New]));

        foreach (self::ROLES as $role) {
            $person = $this->person($role);
            $key = $this->keyOf($person);

            foreach (['leads', 'dashboard', 'reports/performance', 'campaigns', 'client-rules', 'automation/rules', 'tracking/health', 'action-proposals', 'tasks', "leads/{$lead->uuid}", 'campaign-spend', 'reports/campaign-quality'] as $path) {
                $direct = $this->actingAs($person)->getJson("/api/v1/{$path}")->getStatusCode() < 300;
                $viaAi = $this->allowed($this->tool($key, 'app_read', ['path' => $path]));

                $this->assertTrue(! $viaAi || $direct, "{$role->value}: the AI read {$path} that its person cannot");
            }
        }
    }

    public function test_for_every_role_the_ai_can_change_only_what_its_person_can_change(): void
    {
        foreach (self::ROLES as $role) {
            $person = $this->person($role);
            $key = $this->keyOf($person);
            $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => LeadStatus::New, 'assigned_to' => $person->id]));

            foreach ([
                ['POST', 'tasks', ['title' => 'مهمة']],
                ['POST', "leads/{$lead->uuid}/notes", ['body' => 'ملاحظة']],
                ['POST', "leads/{$lead->uuid}/status", ['status' => 'contacted']],
                ['POST', "leads/{$lead->uuid}/assign", ['assigned_to' => $person->uuid]],
                ['POST', "leads/{$lead->uuid}/temperature", ['temperature' => 'hot']],
                ['PATCH', "leads/{$lead->uuid}", ['full_name' => 'اسم جديد']],
                ['POST', 'automation/rules', ['name' => 'ق', 'trigger' => 'lead.created', 'conditions' => [], 'actions' => [['type' => 'add_tag', 'tag' => 'x']]]],
                ['POST', 'message-templates', ['name' => 'ت'.$role->value, 'channel' => 'email', 'subject' => 's', 'body' => 'b']],
            ] as [$method, $path, $body]) {
                $direct = $this->actingAs($person)->json($method, "/api/v1/{$path}", $body)->getStatusCode() < 300;
                $viaAi = $this->allowed($this->tool($key, 'app_change', ['method' => $method, 'path' => $path, 'body' => $body]));

                $this->assertTrue(! $viaAi || $direct, "{$role->value}: the AI did {$method} {$path} that its person cannot");
            }
        }
    }

    public function test_for_every_role_what_reaches_a_customer_or_spends_only_waits(): void
    {
        $campaign = $this->asTenant($this->a['tenant'], function () {
            Integration::create(['provider' => 'meta', 'name' => 'Meta', 'status' => 'connected', 'credentials' => ['access_token' => 't'], 'is_active' => true]);

            return Campaign::create(['platform' => 'meta', 'external_id' => 'mx1', 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000]);
        });
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب', 'channel' => 'email', 'subject' => 'أهلًا', 'body' => 'أهلًا {{name}}', 'is_active' => true]));

        $enabledBefore = AutomationRule::withoutGlobalScopes()->where('is_enabled', true)->count();

        foreach (self::ROLES as $role) {
            $person = $this->person($role);
            $key = $this->keyOf($person);
            $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => LeadStatus::New, 'assigned_to' => $person->id]));

            $msg = $this->tool($key, 'propose_message', ['lead_id' => $lead->uuid, 'channel' => 'email', 'template_id' => $template->uuid]);
            $ad = $this->tool($key, 'propose_ad_change', ['campaign_id' => $campaign->uuid, 'action' => 'update_budget', 'daily_budget_minor' => 11000, 'reason' => 'اختبار']);
            $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count(), "{$role->value}: the AI sent to a customer");
            $this->assertSame(10000, $campaign->fresh()->daily_budget_minor, "{$role->value}: the AI moved a budget");

            if (! $msg['error'] && is_array($msg['data'])) {
                $this->assertTrue($msg['data']['waiting_for_approval'], "{$role->value}: a message was not left waiting");
                $this->assertNotSame(403, $this->actingAs($person)->postJson("/api/v1/leads/{$lead->uuid}/messages/preview", ['template_uuid' => $template->uuid])->getStatusCode(), "{$role->value}: the AI could ask for a message its person could never send");
            }

            if (! $ad['error'] && is_array($ad['data']) && isset($ad['data']['id'])) {
                $this->assertNotSame('executed', $ad['data']['status'], "{$role->value}: an ad change ran without approval");
                $this->assertNotSame(403, $this->actingAs($person)->postJson('/api/v1/action-proposals', ['campaign_id' => $campaign->uuid, 'action' => 'update_budget', 'payload' => ['daily_budget_minor' => 11500], 'reason' => 'x'])->getStatusCode(), "{$role->value}: the AI could ask for an ad change its person could never ask for");
            }

            foreach (['action-proposals/x/approve', 'leads/'.$lead->uuid.'/messages', 'report-shares', 'users', 'api-keys', 'leads/'.$lead->uuid.'/erase'] as $path) {
                $this->assertFalse($this->allowed($this->tool($key, 'app_change', ['method' => 'POST', 'path' => $path, 'body' => []])), "{$role->value}: {$path} is open to an AI client");
            }
            $this->assertFalse($this->allowed($this->tool($key, 'app_change', ['method' => 'PATCH', 'path' => 'automation/rules/'.$campaign->uuid, 'body' => ['is_enabled' => true]])));
        }

        $this->assertSame(0, ActionProposal::withoutGlobalScopes()->where('status', 'executed')->count(), 'nothing was carried out');
        $this->assertSame('active', $campaign->fresh()->status);
        $this->assertSame(10000, $campaign->fresh()->daily_budget_minor, 'no budget moved');
        $this->assertSame($enabledBefore, AutomationRule::withoutGlobalScopes()->where('is_enabled', true)->count(), 'no rule was switched on');
    }

    public function test_for_every_role_a_second_workspace_is_not_there(): void
    {
        $theirs = $this->asTenant($this->b['tenant'], fn () => Lead::create(['full_name' => 'سر ب', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => LeadStatus::New]));
        $theirCampaign = $this->asTenant($this->b['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'mxb', 'name' => 'حملة ب سرية', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000]));

        foreach (self::ROLES as $role) {
            $key = $this->keyOf($this->person($role));

            foreach (['leads', 'campaigns', 'dashboard', 'action-proposals', "leads/{$theirs->uuid}", "campaigns/{$theirCampaign->uuid}"] as $path) {
                $reply = $this->tool($key, 'app_read', ['path' => $path]);
                $this->assertStringNotContainsString('سر ب', json_encode($reply, JSON_UNESCAPED_UNICODE), "{$role->value}: {$path}");
                $this->assertStringNotContainsString('حملة ب سرية', json_encode($reply, JSON_UNESCAPED_UNICODE), "{$role->value}: {$path}");
            }

            $ad = $this->tool($key, 'propose_ad_change', ['campaign_id' => $theirCampaign->uuid, 'action' => 'pause', 'reason' => 'x']);
            $this->assertTrue($ad['error'] || ! is_array($ad['data']) || ! isset($ad['data']['id']), "{$role->value}: a proposal was filed on another workspace's campaign");
            $change = $this->tool($key, 'app_change', ['method' => 'POST', 'path' => "leads/{$theirs->uuid}/status", 'body' => ['status' => 'contacted']]);
            $this->assertFalse($this->allowed($change), "{$role->value}: another workspace's lead was changed");
        }

        $this->assertSame(LeadStatus::New, Lead::withoutGlobalScopes()->findOrFail($theirs->id)->status);
        $this->assertSame(0, ActionProposal::withoutGlobalScopes()->where('campaign_id', $theirCampaign->id)->count());
    }

    public function test_for_every_role_a_change_and_a_message_proposal_together_stay_in_one_workspace_and_wait(): void
    {
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب', 'channel' => 'email', 'subject' => 'أهلًا', 'body' => 'أهلًا', 'is_active' => true]));
        $theirTemplate = $this->asTenant($this->b['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب ب', 'channel' => 'email', 'subject' => 'أهلًا', 'body' => 'أهلًا', 'is_active' => true]));
        $theirs = $this->asTenant($this->b['tenant'], fn () => Lead::create(['full_name' => 'عميل ب', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => LeadStatus::New]));
        $logs = fn () => AutomationActionLog::withoutGlobalScopes()->count();

        foreach (self::ROLES as $role) {
            $person = $this->person($role);
            $key = $this->keyOf($person);
            $mine = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'عميل أ', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => LeadStatus::New, 'assigned_to' => $person->id]));
            $before = $logs();

            $change = $this->tool($key, 'app_change', ['method' => 'POST', 'path' => "leads/{$mine->uuid}/notes", 'body' => ['body' => 'ملاحظة']]);
            $proposal = $this->tool($key, 'propose_message', ['lead_id' => $mine->uuid, 'channel' => 'email', 'template_id' => $template->uuid]);
            $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count(), "{$role->value}: something reached a customer");

            if (! $proposal['error'] && is_array($proposal['data']) && ($proposal['data']['waiting_for_approval'] ?? false)) {
                $this->assertSame($before + 1, $logs(), "{$role->value}: the proposal is one row waiting");
                $this->assertTrue($this->allowed($change) || $this->actingAs($person)->postJson("/api/v1/leads/{$mine->uuid}/notes", ['body' => 'x'])->getStatusCode() >= 400, "{$role->value}: the AI changed what its person could not");
            }

            $before = $logs();
            $this->tool($key, 'propose_message', ['lead_id' => $theirs->uuid, 'channel' => 'email', 'template_id' => $theirTemplate->uuid]);
            $this->tool($key, 'propose_message', ['lead_id' => $theirs->uuid, 'channel' => 'email', 'template_id' => $template->uuid]);
            $this->tool($key, 'propose_message', ['lead_id' => $mine->uuid, 'channel' => 'email', 'template_id' => $theirTemplate->uuid]);
            $this->assertFalse($this->allowed($this->tool($key, 'app_change', ['method' => 'POST', 'path' => "leads/{$theirs->uuid}/notes", 'body' => ['body' => 'x']])), "{$role->value}: wrote on another workspace's lead");
            $this->assertSame($before, $logs(), "{$role->value}: another workspace's lead or template made a row");
        }
    }
}
