<?php

namespace Tests\Feature;

use App\Models\AgentMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Notes are a person's own, hold nothing secret, and reach the model only in that person's conversations. */
class AgentMemoryTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Memory Co');
    }

    private function add(string $body, ?array $tenant = null)
    {
        return $this->actingAs(($tenant ?? $this->t)['admin'])->postJson('/api/v1/agents/memory', ['body' => $body]);
    }

    public function test_notes_are_ones_own_and_secrets_are_refused(): void
    {
        $id = $this->add('اعرض لي الأرقام باختصار')->assertCreated()->json('data.note.id');
        $other = $this->provisionTenant('Other Memory');

        $this->actingAs($other['admin'])->getJson('/api/v1/agents/memory')->assertOk()->assertJsonCount(0, 'data.notes');
        $this->actingAs($other['admin'])->deleteJson("/api/v1/agents/memory/{$id}")->assertNotFound();

        foreach (['كلمة المرور abc', 'مفتاحي sk-abcdefgh12345678', 'كلمني على 0501234567', 'راسل salem@example.com'] as $private) {
            $this->add($private)->assertStatus(422);
        }

        $this->assertSame(1, AgentMemory::withoutGlobalScopes()->count());
        $this->actingAs($this->t['admin'])->deleteJson("/api/v1/agents/memory/{$id}")->assertOk();
        $this->assertSame(0, AgentMemory::withoutGlobalScopes()->count());
    }

    public function test_the_model_is_told_only_the_askers_notes(): void
    {
        config(['services.anthropic.key' => 'test-key-not-real']);
        Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => 'تم']], 'stop_reason' => 'end_turn'])]);
        $other = $this->provisionTenant('Other Memory');
        $this->add('أحب الإجابة القصيرة')->assertCreated();
        $this->add('ملاحظة شركة ثانية', $other)->assertCreated();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/agents/conversations', ['message' => 'كيف الأداء؟'])->assertCreated();

        Http::assertSent(function ($request) {
            $system = json_encode($request->data()['system'] ?? [], JSON_UNESCAPED_UNICODE);

            return str_contains($system, 'أحب الإجابة القصيرة') && ! str_contains($system, 'ملاحظة شركة ثانية');
        });
    }
}
