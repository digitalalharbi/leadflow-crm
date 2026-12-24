<?php

namespace Tests\Feature;

use App\Domain\Sequences\ContactSequenceEngine;
use App\Domain\Sequences\SequenceMessage;
use App\Enums\Role;
use App\Models\ContactSequence;
use App\Models\ContactSequenceRun;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A different wording for each attempt of the follow-up sequence (lane journey, spec §5), shown to the rep for the
 * attempt the lead is really on, never carrying a placeholder nothing can fill, and gone the moment the chase stops.
 *
 * Tenant isolation: workspace B cannot read workspace A's per-attempt wording (`test_another_workspace_cannot_read_the_wording`).
 */
class SequenceStepMessagesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Steps A');
        $this->b = $this->provisionTenant('Steps B');
        $this->withoutJourney($this->a['tenant']);
        $this->rep = $this->makeUser($this->a['tenant'], Role::Sales);
    }

    private function sequence(array $attributes = []): ContactSequence
    {
        return $this->asTenant($this->a['tenant'], fn () => ContactSequence::create($attributes + [
            'name' => 'تسلسل', 'is_enabled' => true, 'first_due_minutes' => 15, 'gaps' => [60, 120], 'max_attempts' => 4,
            'working_hours_only' => false, 'missed_grace_minutes' => 60, 'max_missed' => 2,
            'message_template' => 'عام {{name}}',
            'step_messages' => ['أول مرة {{name}} من {{agent}}', null, 'آخر محاولة {{name}}، {{project}}'],
        ]));
    }

    private function runningLead(ContactSequence $sequence, int $attempts, array $lead = []): array
    {
        $model = $this->asTenant($this->a['tenant'], fn () => Lead::create($lead + ['full_name' => 'نورة السالم', 'phone_normalized' => '+9665003'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $this->rep->id]));
        $run = $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::create([
            'lead_id' => $model->id, 'contact_sequence_id' => $sequence->id, 'sequence_version' => 1,
            'status' => ContactSequenceRun::ACTIVE, 'attempts' => $attempts, 'next_due_at' => now()->addMinutes(10),
        ]));

        return [$model, $run];
    }

    private function messageOf(Lead $lead): ?array
    {
        return collect($this->actingAs($this->rep)->getJson('/api/v1/my-day')->assertOk()->json('data.items'))->firstWhere('id', $lead->uuid)['message'] ?? null;
    }

    public function test_each_attempt_is_offered_its_own_wording_with_the_general_one_as_the_fallback(): void
    {
        $sequence = $this->sequence();

        [$first] = $this->runningLead($sequence, 0);
        [$second] = $this->runningLead($sequence, 1);
        [$third] = $this->runningLead($sequence, 2);
        [$fourth] = $this->runningLead($sequence, 3);

        $this->assertSame('أول مرة نورة من '.$this->rep->name, $this->messageOf($first)['text']);
        $this->assertSame(1, $this->messageOf($first)['attempt']);
        // Attempt 2 has no wording of its own: the general one.
        $this->assertSame('عام نورة', $this->messageOf($second)['text']);
        // Attempt 3 carries the project, which this lead does not have: the placeholder is dropped, never sent as braces.
        $this->assertSame('آخر محاولة نورة،', $this->messageOf($third)['text']);
        $this->assertSame('عام نورة', $this->messageOf($fourth)['text']);

        foreach ([$first, $second, $third, $fourth] as $lead) {
            $this->assertStringEndsWith(SequenceMessage::DEFAULT_FOOTER, $this->messageOf($lead)['full'], 'every attempt ends with the opt-out line');
            $this->assertStringNotContainsString('{{', $this->messageOf($lead)['full']);
        }
    }

    public function test_an_unanswered_call_moves_the_lead_to_the_next_attempts_wording(): void
    {
        $sequence = $this->sequence(['step_messages' => ['واحد', 'اثنين', 'ثلاثة'], 'message_template' => null]);
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'سعد', 'phone_normalized' => '+9665004'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $this->rep->id]));
        $this->asTenant($this->a['tenant'], fn () => app(ContactSequenceEngine::class)->start($lead));

        $this->assertSame('واحد', $this->messageOf($lead)['text']);

        $this->asTenant($this->a['tenant'], fn () => app(ContactSequenceEngine::class)->outcome($lead->fresh(), 'no_answer'));
        $this->assertSame('اثنين', $this->messageOf($lead)['text']);

        $this->asTenant($this->a['tenant'], fn () => app(ContactSequenceEngine::class)->stopFor($lead->fresh(), 'replied'));
        $this->assertNull($this->messageOf($lead), 'a customer who replied is offered no more scripted words');
    }

    public function test_nothing_is_offered_to_someone_who_opted_out_or_when_nothing_honest_is_left(): void
    {
        $sequence = $this->sequence();
        [$optedOut] = $this->runningLead($sequence, 0);
        Lead::withoutGlobalScopes()->whereKey($optedOut->id)->update(['whatsapp_opt_out_at' => now()]);
        $this->assertNull($this->messageOf($optedOut));

        // Wording that is only placeholders nothing can fill (written around the API) offers nothing, not a stub.
        $sequence->forceFill(['step_messages' => ['{{project}} {{nope}}'], 'message_template' => '{{project}}'])->save();
        $only = $sequence->fresh();
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'ليان', 'phone_normalized' => '+9665005'.self::uniqueDigits(5), 'status' => 'new']));
        $message = SequenceMessage::for($only, $lead, 'م', 'ش', 1);

        $this->assertNull($message['full']);
        $this->assertSame('unfilled', $message['blocked']);
    }

    public function test_the_api_saves_per_attempt_wording_and_refuses_a_placeholder_nothing_can_fill(): void
    {
        $admin = $this->actingAs($this->a['admin']);

        $saved = $admin->putJson('/api/v1/automation/sequence', ['max_attempts' => 3, 'step_messages' => ['  هلا {{name}}  ', '', 'آخر مرة', '', null]])->assertOk();
        $saved->assertJsonPath('data.sequence.step_messages', ['هلا {{name}}', null, 'آخر مرة'])
            ->assertJsonPath('data.sequence.placeholders', SequenceMessage::PLACEHOLDERS);

        $admin->putJson('/api/v1/automation/sequence', ['step_messages' => ['هلا {{nmae}}']])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['message_template' => 'هلا {{custmer}}'])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['step_messages' => array_fill(0, 16, 'x')])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['step_messages' => [str_repeat('ا', SequenceMessage::MAX_TEMPLATE + 1)]])->assertStatus(422);

        // The same list cleared: the product's wording is back for every attempt.
        $admin->putJson('/api/v1/automation/sequence', ['step_messages' => []])->assertOk()->assertJsonPath('data.sequence.step_messages', [null, null, null]);
    }

    public function test_a_sales_person_cannot_write_the_wording(): void
    {
        $this->actingAs($this->rep)->putJson('/api/v1/automation/sequence', ['step_messages' => ['x']])->assertForbidden();
    }

    public function test_another_workspace_cannot_read_the_wording(): void
    {
        $this->sequence(['step_messages' => ['سر الشركة أ']]);

        $seen = $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/sequence')->assertOk();
        $this->assertSame([null, null, null, null, null], $seen->json('data.sequence.step_messages'));
        $this->assertStringNotContainsString('سر الشركة أ', $seen->getContent());
    }
}
