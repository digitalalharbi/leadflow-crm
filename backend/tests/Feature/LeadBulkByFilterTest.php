<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadFeedUpdate;
use App\Events\LeadLost;
use App\Events\LeadOutcomeRecorded;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\DataExport;
use App\Models\Lead;
use App\Models\LeadBulkOperation;
use App\Models\LostReason;
use App\Models\PermissionRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Every lead matching the filters", beyond the page on screen: the set is frozen at the click, applied in the
 * background through the single-lead rules, bounded, and never reaches another company's leads — by filter or by id.
 * The same goes for exporting only the ticked leads.
 */
class LeadBulkByFilterTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // What follows a lead's change (automation, live updates) is not under test here, and its queued listeners
        // cannot be unserialised on PHP 8.3 locally (CI runs 8.4).
        Event::fake([LeadSignal::class, LeadAssigned::class, LeadQualified::class, LeadWon::class, LeadLost::class, LeadStageChanged::class, LeadReplied::class, LeadCreated::class, LeadOutcomeRecorded::class]);
        $this->a = $this->provisionTenant('Filter A');
        $this->b = $this->provisionTenant('Filter B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل '.random_int(100, 999),
            'phone_normalized' => '+9665'.random_int(10000000, 99999999),
            'status' => 'new',
        ], $attributes)));
    }

    private function bulkAll($as, array $filters, array $payload)
    {
        return $this->actingAs($as)->postJson('/api/v1/leads/bulk', $payload + ['select' => 'filter', 'filters' => $filters]);
    }

    public function test_every_match_is_changed_and_another_company_is_never_touched(): void
    {
        $hot = [$this->lead($this->a, ['temperature' => 'hot']), $this->lead($this->a, ['temperature' => 'hot'])];
        $cold = $this->lead($this->a, ['temperature' => 'cold']);
        $theirs = $this->lead($this->b, ['temperature' => 'hot']);

        $res = $this->bulkAll($this->a['admin'], ['temperature' => ['hot']], ['action' => 'status', 'status' => 'contacted'])->assertCreated();

        $this->assertSame(2, $res->json('data.operation.total'));

        $op = $this->actingAs($this->a['admin'])->getJson('/api/v1/leads/bulk/'.$res->json('data.operation.id'))->assertOk();
        $this->assertSame('done', $op->json('data.operation.status'));
        $this->assertSame(2, $op->json('data.operation.done'));
        $this->assertSame(2, $op->json('data.operation.processed'));

        foreach ($hot as $lead) {
            $this->assertSame('contacted', $this->asTenant($this->a['tenant'], fn () => $lead->fresh()->status->value));
            $this->assertDatabaseHas('lead_activities', ['lead_id' => $lead->id, 'type' => 'status_changed']);
        }
        $this->assertSame('new', $this->asTenant($this->a['tenant'], fn () => $cold->fresh()->status->value));
        $this->assertSame('new', $this->asTenant($this->b['tenant'], fn () => $theirs->fresh()->status->value));
    }

    public function test_another_companys_lead_ids_and_filters_match_nothing(): void
    {
        $theirs = $this->lead($this->b, ['temperature' => 'hot']);

        // The id of a foreign lead put in the filter is the same as no lead at all.
        $this->bulkAll($this->a['admin'], ['ids' => [$theirs->uuid]], ['action' => 'temperature', 'temperature' => 'cold'])
            ->assertStatus(422)->assertJsonValidationErrors('filters');

        // A filter that only the other company's data satisfies matches nothing here.
        $this->bulkAll($this->a['admin'], ['temperature' => ['hot']], ['action' => 'delete', 'confirm' => true])
            ->assertStatus(422)->assertJsonValidationErrors('filters');

        $this->assertSame(0, LeadBulkOperation::withoutGlobalScopes()->count());
        $this->assertNotNull($this->asTenant($this->b['tenant'], fn () => Lead::find($theirs->id)));
        $this->assertSame('hot', $this->asTenant($this->b['tenant'], fn () => $theirs->fresh()->temperature->value));
    }

    public function test_a_run_belongs_to_the_person_who_started_it(): void
    {
        $this->lead($this->a, ['temperature' => 'hot']);
        $id = $this->bulkAll($this->a['admin'], [], ['action' => 'temperature', 'temperature' => 'cold'])->assertCreated()->json('data.operation.id');

        $this->actingAs($this->makeUser($this->a['tenant'], Role::Manager))->getJson('/api/v1/leads/bulk/'.$id)->assertNotFound();
        $this->actingAs($this->b['admin'])->getJson('/api/v1/leads/bulk/'.$id)->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/leads/bulk/'.$id)->assertOk();
    }

    public function test_a_rep_only_ever_reaches_their_own_leads_even_with_no_filter(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $mine = $this->lead($this->a, ['assigned_to' => $rep->id]);
        $notMine = $this->lead($this->a);

        $res = $this->bulkAll($rep, [], ['action' => 'temperature', 'temperature' => 'hot'])->assertCreated();

        $this->assertSame(1, $res->json('data.operation.total'));
        $this->assertSame('hot', $this->asTenant($this->a['tenant'], fn () => $mine->fresh()->temperature->value));
        $this->assertNotSame('hot', $this->asTenant($this->a['tenant'], fn () => $notMine->fresh()->temperature?->value));
    }

    public function test_a_rep_cannot_delete_or_reassign_through_a_filter_either(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $other = $this->makeUser($this->a['tenant'], Role::Sales);
        $mine = $this->lead($this->a, ['assigned_to' => $rep->id]);

        $id = $this->bulkAll($rep, [], ['action' => 'assign', 'assigned_to' => $other->uuid])->assertCreated()->json('data.operation.id');
        $op = $this->actingAs($rep)->getJson('/api/v1/leads/bulk/'.$id)->json('data.operation');
        $this->assertSame(0, $op['done']);
        $this->assertSame(1, $op['skipped']['forbidden']);
        $this->assertSame($rep->id, $this->asTenant($this->a['tenant'], fn () => $mine->fresh()->assigned_to));

        $id = $this->bulkAll($rep, [], ['action' => 'delete', 'confirm' => true])->assertCreated()->json('data.operation.id');
        $this->assertSame(1, $this->actingAs($rep)->getJson('/api/v1/leads/bulk/'.$id)->json('data.operation.skipped.forbidden'));
        $this->assertNotNull($this->asTenant($this->a['tenant'], fn () => Lead::find($mine->id)));
    }

    public function test_delete_needs_confirmation_and_a_loss_needs_its_reason_before_anything_is_queued(): void
    {
        $this->lead($this->a);

        $this->bulkAll($this->a['admin'], [], ['action' => 'delete'])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->bulkAll($this->a['admin'], [], ['action' => 'status', 'status' => 'lost'])->assertStatus(422)->assertJsonValidationErrors('lost_reason_id');
        $this->bulkAll($this->a['admin'], [], ['action' => 'status', 'status' => 'lost', 'lost_reason_id' => (string) Str::uuid()])->assertStatus(422)->assertJsonValidationErrors('lost_reason_id');

        $this->assertSame(0, LeadBulkOperation::withoutGlobalScopes()->count());

        $reason = $this->asTenant($this->a['tenant'], fn () => LostReason::where('key', 'budget')->first());
        $this->bulkAll($this->a['admin'], [], ['action' => 'status', 'status' => 'lost', 'lost_reason_id' => $reason->uuid])->assertCreated();
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => Lead::where('status', 'lost')->count()));
    }

    public function test_the_run_is_bounded(): void
    {
        config(['leads.bulk_filter_max' => 2]);
        foreach (range(1, 3) as $_) {
            $this->lead($this->a);
        }

        $this->bulkAll($this->a['admin'], [], ['action' => 'temperature', 'temperature' => 'hot'])->assertStatus(422)->assertJsonValidationErrors('filters');
        $this->assertSame(0, LeadBulkOperation::withoutGlobalScopes()->count());
    }

    public function test_only_two_runs_may_wait_at_once(): void
    {
        $this->lead($this->a);
        foreach (range(1, 2) as $_) {
            $this->asTenant($this->a['tenant'], fn () => LeadBulkOperation::create([
                'user_id' => $this->a['admin']->id, 'action' => 'tags', 'lead_ids' => [], 'status' => 'running', 'total' => 1,
            ]));
        }

        $this->bulkAll($this->a['admin'], [], ['action' => 'temperature', 'temperature' => 'hot'])->assertStatus(429);
    }

    public function test_a_phone_search_cannot_pick_leads_for_a_role_that_may_not_read_phone_numbers(): void
    {
        $this->lead($this->a, ['full_name' => 'Visible', 'phone_normalized' => '+966511112222', 'phone' => '0511112222']);

        // The admin finds it by number, and a bulk run narrowed by that number covers exactly that lead.
        $this->bulkAll($this->a['admin'], ['search' => '0511112222'], ['action' => 'temperature', 'temperature' => 'hot'])
            ->assertCreated()->assertJsonPath('data.operation.total', 1);

        // Someone kept from contact details cannot choose leads by guessing one, in the queued run or in the list.
        $blind = $this->makeUser($this->a['tenant'], Role::SalesManager);
        $this->asTenant($this->a['tenant'], fn () => PermissionRule::create(['layer' => 'user', 'user_id' => $blind->id, 'permission' => 'contacts.view', 'effect' => 'deny']));

        $this->bulkAll($blind, ['search' => '0511112222'], ['action' => 'temperature', 'temperature' => 'hot'])
            ->assertStatus(422)->assertJsonValidationErrors('filters');

        // Nor in a background export, which runs outside the request: the search must still see who is asking.
        $this->asTenant($this->a['tenant'], fn () => PermissionRule::create(['layer' => 'user', 'user_id' => $blind->id, 'permission' => 'leads.export', 'effect' => 'allow']));
        $res = $this->actingAs($blind)->postJson('/api/v1/exports', ['kind' => 'leads', 'format' => 'csv', 'filters' => ['search' => '0511112222']])->assertCreated();
        $this->assertSame(0, DataExport::withoutGlobalScopes()->where('uuid', $res->json('data.export.id'))->value('rows'));
    }

    public function test_only_the_ticked_leads_are_exported_without_formula_injection(): void
    {
        $one = $this->lead($this->a, ['full_name' => '=cmd|calc']);
        $two = $this->lead($this->a, ['full_name' => 'Second']);
        $this->lead($this->a, ['full_name' => 'Unticked']);
        $theirs = $this->lead($this->b, ['full_name' => 'Foreign']);

        $res = $this->actingAs($this->a['admin'])->postJson('/api/v1/exports', [
            'kind' => 'leads', 'format' => 'csv', 'filters' => ['ids' => [$one->uuid, $two->uuid, $theirs->uuid, 'not-a-uuid']],
        ])->assertCreated();

        $row = DataExport::withoutGlobalScopes()->where('uuid', $res->json('data.export.id'))->firstOrFail();
        $csv = Storage::disk('local')->get($row->path);

        $this->assertSame(2, $row->fresh()->rows);
        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringContainsString('Second', $csv);
        $this->assertStringNotContainsString('Unticked', $csv);
        $this->assertStringNotContainsString('Foreign', $csv);
    }

    public function test_an_export_of_ticked_leads_never_falls_back_to_everything(): void
    {
        $this->lead($this->a, ['full_name' => 'Everyone']);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/exports', ['kind' => 'leads', 'format' => 'csv', 'filters' => ['ids' => ['nope']]])
            ->assertStatus(422);

        // Another company's ids alone give an empty file, not this company's list.
        $theirs = $this->lead($this->b);
        $res = $this->actingAs($this->a['admin'])->postJson('/api/v1/exports', ['kind' => 'leads', 'format' => 'csv', 'filters' => ['ids' => [$theirs->uuid]]])->assertCreated();
        $row = DataExport::withoutGlobalScopes()->where('uuid', $res->json('data.export.id'))->firstOrFail();
        $this->assertSame(0, $row->rows);
        $this->assertStringNotContainsString('Everyone', Storage::disk('local')->get($row->path));
    }

    private function field(array $t, string $key, string $type, array $options = []): CustomField
    {
        return $this->asTenant($t['tenant'], fn () => CustomField::create(['key' => $key, 'label' => $key, 'type' => $type, 'options' => $options ?: null, 'is_active' => true, 'sort_order' => 1]));
    }

    private function answer(array $t, Lead $lead, CustomField $field, ?string $value): void
    {
        $this->asTenant($t['tenant'], fn () => CustomFieldValue::create(['custom_field_id' => $field->id, 'lead_id' => $lead->id, 'value' => $value]));
    }

    private function listed(array $query): array
    {
        return collect($this->actingAs($this->a['admin'])->getJson('/api/v1/leads?'.http_build_query($query))->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_leads_filter_by_a_custom_field_by_its_own_type(): void
    {
        $budget = $this->field($this->a, 'budget_band', 'select', ['low', 'high']);
        $notes = $this->field($this->a, 'notes_text', 'text');
        $vip = $this->field($this->a, 'is_vip', 'boolean');
        $size = $this->field($this->a, 'family_size', 'number');
        $visit = $this->field($this->a, 'visit_on', 'date');

        $one = $this->lead($this->a);
        $two = $this->lead($this->a);
        $none = $this->lead($this->a);
        $this->answer($this->a, $one, $budget, 'High');
        $this->answer($this->a, $two, $budget, 'low');
        $this->answer($this->a, $one, $notes, 'wants a garden, 100% sure');
        $this->answer($this->a, $one, $vip, '1');
        $this->answer($this->a, $two, $vip, '');
        $this->answer($this->a, $one, $size, '4');
        $this->answer($this->a, $two, $size, 'not a number');
        $this->answer($this->a, $one, $visit, '2026-12-30');
        $this->answer($this->a, $two, $visit, '2026-11-01');

        $this->assertSame([$one->uuid], $this->listed(['cf' => ['budget_band' => ['high']]]));
        $this->assertSame([$one->uuid], $this->listed(['cf' => ['notes_text' => 'garden']]));
        // A percent sign is text, never a wildcard: '%' alone finds only the lead whose note contains one.
        $this->assertSame([$one->uuid], $this->listed(['cf' => ['notes_text' => '100%']]));
        $this->assertSame([$one->uuid], $this->listed(['cf' => ['notes_text' => '%']]));
        $this->assertSame([$one->uuid], $this->listed(['cf' => ['is_vip' => '1']]));
        // "No" means someone answered no; a lead nobody asked is not a "no".
        $this->assertSame([$two->uuid], $this->listed(['cf' => ['is_vip' => '0']]));
        $this->assertSame([$one->uuid], $this->listed(['cf' => ['family_size' => ['from' => 3, 'to' => 9]]]));
        $this->assertSame([$one->uuid], $this->listed(['cf' => ['visit_on' => ['from' => '2026-12-01']]]));
        // Two fields together narrow, they do not add.
        $this->assertSame([$one->uuid], $this->listed(['cf' => ['budget_band' => ['high'], 'is_vip' => '1']]));
        // A field that does not exist matches nothing — not everything.
        $this->assertSame([], $this->listed(['cf' => ['nope' => ['x']]]));
    }

    public function test_another_companys_custom_field_and_answers_never_match(): void
    {
        $theirField = $this->field($this->b, 'budget_band', 'select', ['high']);
        $theirs = $this->lead($this->b);
        $this->answer($this->b, $theirs, $theirField, 'high');
        $mine = $this->lead($this->a);

        // This company has no such field: nothing matches, and the other company's lead is not revealed.
        $this->assertSame([], $this->listed(['cf' => ['budget_band' => ['high']]]));

        // Even with a field of its own under the same key, only its own answers count.
        $ownField = $this->field($this->a, 'budget_band', 'select', ['high']);
        $this->answer($this->a, $mine, $ownField, 'high');
        $this->assertSame([$mine->uuid], $this->listed(['cf' => ['budget_band' => ['high']]]));

        // And a bulk run over that filter reaches only this company's lead.
        $this->bulkAll($this->a['admin'], ['cf' => ['budget_band' => ['high']]], ['action' => 'temperature', 'temperature' => 'hot'])
            ->assertCreated()->assertJsonPath('data.operation.total', 1);
        $this->assertNotSame('hot', $this->asTenant($this->b['tenant'], fn () => $theirs->fresh()->temperature?->value));
    }

    public function test_the_custom_fields_endpoint_lists_only_this_companys_active_fields(): void
    {
        $this->field($this->a, 'mine_field', 'text');
        $this->field($this->b, 'theirs_field', 'text');
        $this->asTenant($this->a['tenant'], fn () => CustomField::create(['key' => 'off_field', 'label' => 'off', 'type' => 'text', 'is_active' => false, 'sort_order' => 2]));

        $keys = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/leads/custom-fields')->assertOk()->json('data.fields'))->pluck('key')->all();

        $this->assertSame(['mine_field'], $keys);
    }

    public function test_a_bulk_action_tells_the_other_open_screens_once(): void
    {
        Event::fake([LeadFeedUpdate::class, LeadSignal::class, LeadAssigned::class, LeadQualified::class, LeadWon::class, LeadLost::class, LeadStageChanged::class, LeadReplied::class, LeadCreated::class, LeadOutcomeRecorded::class]);
        $one = $this->lead($this->a);
        $two = $this->lead($this->a);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/leads/bulk', ['action' => 'temperature', 'temperature' => 'hot', 'ids' => [$one->uuid, $two->uuid]])->assertOk();
        Event::assertDispatchedTimes(LeadFeedUpdate::class, 1);

        $this->bulkAll($this->a['admin'], [], ['action' => 'temperature', 'temperature' => 'cold'])->assertCreated();
        Event::assertDispatchedTimes(LeadFeedUpdate::class, 2);

        // Nothing changed, nothing to tell.
        $this->actingAs($this->a['admin'])->postJson('/api/v1/leads/bulk', ['action' => 'temperature', 'temperature' => 'cold', 'ids' => [$one->uuid]])->assertOk();
        Event::assertDispatchedTimes(LeadFeedUpdate::class, 2);
    }

    public function test_merging_refuses_itself_and_another_company_and_tells_the_other_screens(): void
    {
        Event::fake([LeadFeedUpdate::class, LeadSignal::class, LeadAssigned::class, LeadQualified::class, LeadWon::class, LeadLost::class, LeadStageChanged::class, LeadReplied::class, LeadCreated::class, LeadOutcomeRecorded::class]);
        $keep = $this->lead($this->a);
        $dup = $this->lead($this->a);
        $theirs = $this->lead($this->b);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$keep->uuid}/merge", ['duplicate_id' => $keep->uuid])->assertStatus(422);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$keep->uuid}/merge", ['duplicate_id' => $theirs->uuid])->assertNotFound();
        Event::assertNotDispatched(LeadFeedUpdate::class);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$keep->uuid}/merge", ['duplicate_id' => $dup->uuid])->assertOk();
        Event::assertDispatched(LeadFeedUpdate::class, fn ($e) => $e->event === 'lead.merged' && $e->leadUuid === $keep->uuid);
        $this->assertNotNull($this->asTenant($this->b['tenant'], fn () => Lead::find($theirs->id)));
    }
}
