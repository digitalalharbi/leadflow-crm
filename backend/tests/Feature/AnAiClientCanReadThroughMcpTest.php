<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** MCP rides on the company's API key: its scopes decide the tools, and another company's data is never reachable. */
class AnAiClientCanReadThroughMcpTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Mcp');
        $this->b = $this->provisionTenant('Beta Mcp');
    }

    private function key(array $tenant, array $scopes): string
    {
        return $this->actingAs($tenant['admin'])->postJson('/api/v1/api-keys', ['name' => 'AI', 'scopes' => $scopes])->assertCreated()->json('data.plain');
    }

    private function rpc(string $key, string $method, array $params = [], int $id = 1)
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$key)
            ->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
    }

    private function lead(array $tenant, string $name): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create(['full_name' => $name, 'phone' => '05'.random_int(10000000, 99999999), 'status' => LeadStatus::New]));
    }

    public function test_the_tools_offered_are_only_the_ones_the_keys_scopes_allow(): void
    {
        $names = collect($this->rpc($this->key($this->a, ['leads:read']), 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();

        $this->assertContains('list_leads', $names);
        $this->assertNotContains('list_projects', $names);
    }

    public function test_a_tool_outside_the_keys_scopes_is_refused_when_called_directly(): void
    {
        $this->rpc($this->key($this->a, ['leads:read']), 'tools/call', ['name' => 'list_projects'])
            ->assertOk()->assertJsonPath('error.code', -32602);
    }

    public function test_another_companys_leads_are_never_returned(): void
    {
        $this->lead($this->a, 'عميل ألفا');
        $theirs = $this->lead($this->b, 'عميل بيتا');
        $key = $this->key($this->a, ['leads:read']);

        $list = $this->rpc($key, 'tools/call', ['name' => 'list_leads'])->assertOk()->json('result.content.0.text');
        $this->assertStringContainsString('عميل ألفا', $list);
        $this->assertStringNotContainsString('عميل بيتا', $list);

        $this->rpc($key, 'tools/call', ['name' => 'get_lead', 'arguments' => ['id' => $theirs->uuid]])
            ->assertOk()->assertJsonPath('result.isError', true);
    }

    public function test_a_missing_or_bad_key_is_refused(): void
    {
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401);
    }

    public function test_it_answers_initialize_and_ignores_notifications(): void
    {
        $key = $this->key($this->a, ['leads:read']);

        $this->rpc($key, 'initialize')->assertOk()->assertJsonPath('result.serverInfo.name', 'mohtam');

        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$key)
            ->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
    }

    public function test_a_reading_key_cannot_write_and_a_writing_key_adds_one_note_and_one_task(): void
    {
        $lead = $this->lead($this->a, 'عميل ألفا');
        $theirs = $this->lead($this->b, 'عميل بيتا');
        $note = ['name' => 'add_lead_note', 'arguments' => ['id' => $lead->uuid, 'body' => 'يفضّل الاتصال مساءً']];

        $this->rpc($this->key($this->a, ['leads:read']), 'tools/call', $note)->assertJsonPath('error.code', -32602);
        $this->assertSame(0, LeadNote::withoutGlobalScopes()->count());

        $key = $this->key($this->a, ['notes:write', 'tasks:write']);
        $this->rpc($key, 'tools/call', $note)->assertOk()->assertJsonMissingPath('result.isError');

        $task = ['name' => 'create_follow_up_task', 'arguments' => ['id' => $lead->uuid, 'title' => 'اتصل مساءً']];
        $this->rpc($key, 'tools/call', $task)->assertOk();
        $this->rpc($key, 'tools/call', $task)->assertOk();

        $this->rpc($key, 'tools/call', ['name' => 'add_lead_note', 'arguments' => ['id' => $theirs->uuid, 'body' => 'x']])->assertJsonPath('result.isError', true);
        $this->assertSame(1, LeadNote::withoutGlobalScopes()->count());
        $this->assertSame(1, Task::withoutGlobalScopes()->where('title', 'اتصل مساءً')->count());
    }

    public function test_the_report_counts_only_this_company(): void
    {
        $this->lead($this->a, 'عميل ألفا');
        $this->lead($this->b, 'عميل بيتا');

        $text = $this->rpc($this->key($this->a, ['leads:read']), 'tools/call', ['name' => 'leads_report'])->assertOk()->json('result.content.0.text');

        $this->assertSame(1, json_decode($text, true)['total']);
    }
}
