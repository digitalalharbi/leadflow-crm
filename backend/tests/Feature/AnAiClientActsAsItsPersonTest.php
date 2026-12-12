<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The MCP's app tools: what the key's person can do, through the app's own routes, and nothing that reaches a customer. */
class AnAiClientActsAsItsPersonTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Acts As');
        $this->b = $this->provisionTenant('Other As');
    }

    private function key(array $scopes = ['app:read', 'app:write'], ?array $tenant = null): string
    {
        return $this->actingAs(($tenant ?? $this->a)['admin'])->postJson('/api/v1/api-keys', ['name' => 'AI', 'scopes' => $scopes])->assertCreated()->json('data.plain');
    }

    private function tool(string $key, string $name, array $arguments = [])
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$key)
            ->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]])->assertOk();
    }

    private function data($response): ?array
    {
        return json_decode((string) $response->json('result.content.0.text'), true);
    }

    private function lead(array $tenant, string $name): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create(['full_name' => $name, 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'email' => 'c@customer.test', 'status' => LeadStatus::New]));
    }

    private function stageOf(Lead $lead): LeadStatus
    {
        return Lead::withoutGlobalScopes()->findOrFail($lead->id)->status;
    }

    public function test_it_reads_and_changes_its_own_company_only(): void
    {
        $mine = $this->lead($this->a, 'عميلنا');
        $theirs = $this->lead($this->b, 'عميلهم');
        $key = $this->key();

        $list = $this->data($this->tool($key, 'app_read', ['path' => 'leads']));
        $this->assertSame(200, $list['status']);
        $this->assertStringContainsString('عميلنا', json_encode($list, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('عميلهم', json_encode($list, JSON_UNESCAPED_UNICODE));
        $this->assertSame(404, $this->data($this->tool($key, 'app_read', ['path' => "leads/{$theirs->uuid}"]))['status']);

        $this->assertSame(200, $this->data($this->tool($key, 'app_change', ['method' => 'POST', 'path' => "leads/{$mine->uuid}/status", 'body' => ['status' => 'contacted']]))['status']);
        $this->assertSame(LeadStatus::Contacted, $this->stageOf($mine));
        $this->assertSame(404, $this->data($this->tool($key, 'app_change', ['method' => 'POST', 'path' => "leads/{$theirs->uuid}/status", 'body' => ['status' => 'contacted']]))['status']);
        $this->assertSame(LeadStatus::New, $this->stageOf($theirs));
    }

    public function test_a_wrong_value_is_answered_as_the_screen_would_answer(): void
    {
        $mine = $this->lead($this->a, 'عميلنا');

        $reply = $this->data($this->tool($this->key(), 'app_change', ['method' => 'POST', 'path' => "leads/{$mine->uuid}/status", 'body' => ['status' => 'nonsense']]));

        $this->assertSame(422, $reply['status']);
    }

    public function test_sending_people_keys_and_deleting_are_not_there(): void
    {
        $mine = $this->lead($this->a, 'عميلنا');
        $key = $this->key();

        foreach ([
            ['POST', "leads/{$mine->uuid}/messages"], ['POST', "leads/{$mine->uuid}/emails"], ['POST', 'report-shares'], ['POST', 'users'],
            ['POST', 'api-keys'], ['POST', "leads/{$mine->uuid}/erase"], ['PUT', 'client-rules'], ['DELETE', "leads/{$mine->uuid}"],
        ] as [$method, $path]) {
            $this->tool($key, 'app_change', ['method' => $method, 'path' => $path])->assertJsonPath('result.isError', true);
        }

        foreach (['users', 'api-keys', 'leads/export', "leads/{$mine->uuid}/personal-data", '../platform/tenants', 'leads?x=1'] as $path) {
            $this->tool($key, 'app_read', ['path' => $path])->assertJsonPath('result.isError', true);
        }

        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
    }

    public function test_reading_and_writing_are_separate_scopes(): void
    {
        $reader = $this->key(['app:read']);

        $this->tool($reader, 'app_change', ['method' => 'POST', 'path' => 'tasks', 'body' => ['title' => 'x']])->assertJsonPath('error.code', -32602);
        $this->tool($this->key(['leads:read']), 'app_read', ['path' => 'leads'])->assertJsonPath('error.code', -32602);
    }

    public function test_a_rule_arrives_switched_off_and_cannot_be_switched_on(): void
    {
        $key = $this->key();
        $body = ['name' => 'من المساعد', 'trigger' => 'lead.created', 'is_enabled' => true, 'conditions' => [], 'actions' => [['type' => 'add_tag', 'tag' => 'x']]];

        $created = $this->data($this->tool($key, 'app_change', ['method' => 'POST', 'path' => 'automation/rules', 'body' => $body]));
        $this->assertSame(201, $created['status']);
        $rule = AutomationRule::withoutGlobalScopes()->where('uuid', $created['body']['data']['rule']['id'])->sole();
        $this->assertFalse($rule->is_enabled);

        $this->tool($key, 'app_change', ['method' => 'PATCH', 'path' => "automation/rules/{$rule->uuid}", 'body' => ['is_enabled' => true]])
            ->assertJsonPath('result.isError', true);
        $this->assertFalse($rule->fresh()->is_enabled);
    }

    public function test_a_message_waits_for_a_person(): void
    {
        $mine = $this->lead($this->a, 'عميلنا');
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب', 'channel' => 'email', 'subject' => 'أهلًا', 'body' => 'أهلًا {{name}}', 'is_active' => true]));

        $reply = $this->data($this->tool($this->key(), 'propose_message', ['lead_id' => $mine->uuid, 'channel' => 'email', 'template_id' => $template->uuid]));

        $this->assertTrue($reply['waiting_for_approval']);
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
        $this->assertSame(AutomationActionLog::NEEDS_HUMAN, AutomationActionLog::withoutGlobalScopes()->where('uuid', $reply['id'])->sole()->result);
        $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/history')->assertJsonPath('data.entries.0.can_approve', true);
    }

    public function test_a_key_stops_acting_when_its_person_is_switched_off(): void
    {
        $key = $this->key();
        $this->a['admin']->forceFill(['is_active' => false])->save();

        $this->tool($key, 'app_read', ['path' => 'leads'])->assertJsonPath('result.isError', true);
    }
}
