<?php

namespace Tests\Feature;

use App\Domain\Integrations\SourceCoverage;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\PullFailure;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Rows that stayed unreadable after five tries: listed one by one, tried again safely, never across workspaces. */
class DeadLettersTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Dead Alpha');
        $this->b = $this->provisionTenant('Dead Beta');
    }

    /** @return array{0:Integration,1:array<string,string>} */
    private function dead(array $t, int $attempts = SourceCoverage::DEAD_AFTER): array
    {
        return $this->asTenant($t['tenant'], function () use ($attempts) {
            $integration = Integration::create(['provider' => IntegrationProvider::Meta, 'name' => 'Meta', 'status' => Integration::CONNECTED, 'credentials' => ['access_token' => 'fake'], 'is_active' => true]);
            PullFailure::create(['integration_id' => $integration->id, 'row_key' => 'row-dead', 'error' => 'Bad row', 'attempts' => $attempts, 'first_failed_at' => now()->subDay(), 'last_failed_at' => now()]);
            PullFailure::create(['integration_id' => $integration->id, 'row_key' => 'row-young', 'error' => 'Bad row', 'attempts' => 1, 'first_failed_at' => now(), 'last_failed_at' => now()]);

            return [$integration, ['id' => $integration->uuid.':row-dead']];
        });
    }

    public function test_dead_letters_list_only_the_rows_past_five_tries_in_this_workspace(): void
    {
        $this->dead($this->a);
        $this->dead($this->b);

        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub/dead-letters')->assertOk()->json('data.dead_letters');

        $this->assertCount(1, $list);
        $this->assertSame('row-dead', $list[0]['row_key']);
        $this->assertSame('meta', $list[0]['channel']);
        $this->assertSame('Bad row', $list[0]['reason']);
        $this->assertArrayNotHasKey('payload', $list[0]);
    }

    public function test_trying_a_dead_row_again_clears_it_when_the_pull_takes_it_and_keeps_it_counting_when_not(): void
    {
        [$integration, $ref] = $this->dead($this->a);

        // The source answers and takes the row in: the puller clears the failure as a real pull does.
        $this->mock(LeadPuller::class, function ($mock) use ($integration) {
            $mock->shouldReceive('pull')->once()->andReturnUsing(function () use ($integration) {
                PullFailure::where('integration_id', $integration->id)->where('row_key', 'row-dead')->delete();

                return ['error' => null];
            });
        });

        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/hub/dead-letters/retry', ['ids' => [$ref['id']]])
            ->assertOk()->assertJsonPath('data.results.0.result', 'done');
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => PullFailure::where('row_key', 'row-dead')->count()));
    }

    public function test_a_row_that_still_fails_stays_dead_with_one_more_try(): void
    {
        [, $ref] = $this->dead($this->a);
        $this->mock(LeadPuller::class, fn ($mock) => $mock->shouldReceive('pull')->once()->andReturn(['error' => null]));

        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/hub/dead-letters/retry', ['ids' => [$ref['id']]])
            ->assertOk()->assertJsonPath('data.results.0.result', 'still_failing');
        $this->assertSame(SourceCoverage::DEAD_AFTER + 1, $this->asTenant($this->a['tenant'], fn () => (int) PullFailure::where('row_key', 'row-dead')->value('attempts')));
    }

    public function test_another_workspaces_dead_row_is_not_found_and_a_rep_may_not_retry(): void
    {
        [, $ref] = $this->dead($this->a);
        $this->mock(LeadPuller::class, fn ($mock) => $mock->shouldReceive('pull')->never());

        $this->actingAs($this->b['admin'])->postJson('/api/v1/integrations/hub/dead-letters/retry', ['ids' => [$ref['id']]])
            ->assertOk()->assertJsonPath('data.results.0.result', 'not_found');

        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($rep)->getJson('/api/v1/integrations/hub/dead-letters')->assertForbidden();
        $this->actingAs($rep)->postJson('/api/v1/integrations/hub/dead-letters/retry', ['ids' => [$ref['id']]])->assertForbidden();
    }
}
