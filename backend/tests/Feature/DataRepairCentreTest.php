<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\DataRepair;
use App\Models\EmailDelivery;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The repair centre: historical problems are found and previewed without writing, applied only by an authorised person,
 * recorded with the previous values, and put back by one press within thirty days. Fake rows only; nothing is sent.
 */
class DataRepairCentreTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Repair A');
        $this->b = $this->provisionTenant('Repair B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($attributes + ['full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'platform' => 'snapchat', 'provider' => 'snapchat']));
    }

    private function preview(array $t, string $kind): array
    {
        return $this->actingAs($t['admin'])->getJson("/api/v1/data-quality/repairs/{$kind}")->assertOk()->json('data');
    }

    private function apply(array $t, string $kind, array $keys)
    {
        return $this->actingAs($t['admin'])->postJson("/api/v1/data-quality/repairs/{$kind}/apply", ['keys' => $keys]);
    }

    public function test_attribution_is_previewed_then_applied_then_undone_and_the_payload_is_never_written(): void
    {
        $payload = ['Campaign Name' => 'حملة الشتاء', 'ad_squad_id' => 's-5', 'Ad ID' => 'a-5'];
        $lead = $this->lead($this->a, ['provider_payload' => $payload]);

        $preview = $this->preview($this->a, 'attribution');
        $this->assertCount(1, $preview['items']);
        $this->assertSame($lead->uuid, $preview['items'][0]['key']);
        $fields = array_column($preview['items'][0]['changes'], 'field');
        $this->assertContains('campaign_name', $fields);
        $this->assertNull($lead->fresh()->campaign_name, 'a preview writes nothing');

        $applied = $this->apply($this->a, 'attribution', [$lead->uuid])->assertOk()->json('data');
        $this->assertCount(1, $applied['applied']);

        $fresh = $lead->fresh();
        $this->assertSame('حملة الشتاء', $fresh->campaign_name);
        $this->assertSame('s-5', $fresh->adset_id);
        $this->assertNotNull($fresh->campaign_ref_id);
        $this->assertEquals($payload, $fresh->provider_payload, 'the provider payload is read, never written');

        // Idempotent: the same subject has nothing left to repair.
        $again = $this->apply($this->a, 'attribution', [$lead->uuid])->assertOk()->json('data');
        $this->assertSame([], $again['applied']);
        $this->assertSame(1, $again['skipped']);
        $this->assertSame(1, DataRepair::withoutGlobalScopes()->count());

        $record = DataRepair::withoutGlobalScopes()->first();
        $this->assertSame($this->a['admin']->id, $record->applied_by);
        $this->assertTrue($record->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'data_repair.applied')->where('tenant_id', $this->a['tenant']->id)->exists());
        $this->assertTrue(LeadActivity::withoutGlobalScopes()->where('lead_id', $lead->id)->where('type', ActivityType::Updated->value)->exists(), 'the lead timeline says it');

        $listed = $this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality/repairs/applied')->assertOk()->json('data');
        $this->assertTrue($listed[0]['can_undo']);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertOk();

        $back = $lead->fresh();
        $this->assertNull($back->campaign_name);
        $this->assertNull($back->adset_id);
        $this->assertNull($back->campaign_ref_id);
        $this->assertEquals($payload, $back->provider_payload);
        $this->assertSame(DataRepair::UNDONE, $record->fresh()->status);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertStatus(409);
    }

    public function test_a_value_edited_after_the_repair_is_not_overwritten_by_undo(): void
    {
        $lead = $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'من الحمولة']]);
        $this->apply($this->a, 'attribution', [$lead->uuid])->assertOk();
        $record = DataRepair::withoutGlobalScopes()->first();

        DB::table('leads')->where('id', $lead->id)->update(['campaign_name' => 'عدّلها شخص']);
        $result = $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertOk()->json('data');

        $this->assertSame('عدّلها شخص', $lead->fresh()->campaign_name);
        $this->assertGreaterThanOrEqual(1, $result['conflicts']);
    }

    public function test_an_expired_repair_cannot_be_undone(): void
    {
        $lead = $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'حملة']]);
        $this->apply($this->a, 'attribution', [$lead->uuid])->assertOk();
        $record = DataRepair::withoutGlobalScopes()->first();
        $record->forceFill(['expires_at' => now()->subDay()])->save();

        $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertStatus(409);
        $this->assertSame('حملة', $lead->fresh()->campaign_name);
    }

    public function test_duplicates_merge_with_full_history_and_come_back_on_undo(): void
    {
        // The same person: one stored with a normalised number, one with the number as typed and nothing normalised.
        $keep = $this->lead($this->a, ['full_name' => 'الأقدم', 'phone' => '0551234567', 'phone_normalized' => '+966551234567', 'platform' => 'manual', 'provider' => 'manual']);
        $dup = $this->lead($this->a, ['full_name' => 'الأحدث', 'phone' => '+966 55 123 4567', 'phone_normalized' => null, 'platform' => 'manual', 'provider' => 'manual']);
        DB::table('leads')->where('id', $keep->id)->update(['created_at' => now()->subDays(10)]);
        $this->asTenant($this->a['tenant'], fn () => LeadNote::create(['lead_id' => $dup->id, 'user_id' => $this->a['admin']->id, 'body' => 'ملاحظة على السجل المكرر']));
        // A different person who merely ends in the same nine digits must not be proposed.
        $this->lead($this->a, ['full_name' => 'رقم دولي', 'phone' => '+44 551234567', 'phone_normalized' => null, 'platform' => 'manual', 'provider' => 'manual']);

        $preview = $this->preview($this->a, 'duplicates');
        $this->assertCount(1, $preview['items']);
        $item = $preview['items'][0];
        $this->assertSame($dup->uuid, $item['key']);
        $this->assertSame($keep->uuid, $item['extra']['keep']['key']);
        $this->assertNull($dup->fresh()->merged_into_id, 'preview writes nothing');

        $this->apply($this->a, 'duplicates', [$dup->uuid])->assertOk();

        $this->assertNotNull(Lead::withTrashed()->withoutGlobalScopes()->find($dup->id)->deleted_at, 'retired, never deleted outright');
        $this->assertSame($keep->id, DB::table('lead_notes')->where('body', 'ملاحظة على السجل المكرر')->value('lead_id'), 'the history follows the kept lead');

        $record = DataRepair::withoutGlobalScopes()->first();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertOk();

        $restored = Lead::withoutGlobalScopes()->find($dup->id);
        $this->assertNull($restored->deleted_at);
        $this->assertNull($restored->merged_into_id);
        $this->assertSame($dup->id, DB::table('lead_notes')->where('body', 'ملاحظة على السجل المكرر')->value('lead_id'), 'the note went back to its own record');
        $this->assertFalse(DB::table('lead_activities')->where('lead_id', $keep->id)->where('type', ActivityType::Merged->value)->exists(), 'the merge entry is gone from the kept lead');
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => Lead::query()->where('platform', 'manual')->whereIn('full_name', ['الأقدم', 'الأحدث'])->count()));
    }

    public function test_a_lead_still_new_though_a_person_called_it_is_corrected_and_lost_without_a_reason_is_left_to_a_person(): void
    {
        $called = $this->lead($this->a, ['full_name' => 'اتُّصل به']);
        $this->asTenant($this->a['tenant'], fn () => LeadActivity::create(['lead_id' => $called->id, 'user_id' => $this->a['admin']->id, 'type' => ActivityType::Called, 'description' => 'مكالمة']));
        DB::table('leads')->where('id', $called->id)->update(['first_contact_at' => null, 'status' => 'new']);

        $lost = $this->lead($this->a, ['full_name' => 'خسر بلا سبب']);
        DB::table('leads')->where('id', $lost->id)->update(['status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => null]);

        $preview = $this->preview($this->a, 'stuck_state');
        $byKey = collect($preview['items'])->keyBy('key');
        $this->assertTrue($byKey[$called->uuid]['applicable']);
        $this->assertFalse($byKey[$lost->uuid]['applicable'], 'a reason is a person\'s call');
        $this->assertSame([], $byKey[$lost->uuid]['changes']);

        $this->apply($this->a, 'stuck_state', [$called->uuid, $lost->uuid])->assertOk();

        $this->assertSame('contacted', $called->fresh()->status->value);
        $this->assertNotNull($called->fresh()->first_contact_at);
        $this->assertSame('lost', $lost->fresh()->status->value, 'the lost lead is untouched');
        $this->assertNull($lost->fresh()->lost_reason_id, 'no reason was invented');

        $record = DataRepair::withoutGlobalScopes()->first();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertOk();
        $this->assertSame('new', $called->fresh()->status->value);
        $this->assertNull($called->fresh()->first_contact_at);
    }

    public function test_messages_stuck_sending_are_marked_failed_never_sent_and_can_be_put_back(): void
    {
        $delivery = $this->asTenant($this->a['tenant'], fn () => EmailDelivery::create([
            'kind' => 'report', 'to_email' => 'x@example.test', 'subject' => 'تقرير', 'html' => '<p>x</p>', 'provider' => 'log', 'status' => 'sending',
        ]));
        DB::table('email_deliveries')->where('id', $delivery->id)->update(['updated_at' => now()->subHours(3)]);
        $fresh = $this->asTenant($this->a['tenant'], fn () => EmailDelivery::create([
            'kind' => 'report', 'to_email' => 'y@example.test', 'subject' => 'جارٍ الآن', 'html' => '<p>y</p>', 'provider' => 'log', 'status' => 'sending',
        ]));

        $preview = $this->preview($this->a, 'stuck_messages');
        $this->assertSame(['e:'.$delivery->uuid], array_column($preview['items'], 'key'), 'a send in progress is not stuck');

        $this->apply($this->a, 'stuck_messages', ['e:'.$delivery->uuid])->assertOk();
        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertSame('sending', $fresh->fresh()->status);

        $record = DataRepair::withoutGlobalScopes()->first();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertOk();
        $this->assertSame('sending', $delivery->fresh()->status);
    }

    public function test_a_handed_off_lead_without_its_moment_is_given_the_one_the_timeline_holds_and_the_counter_probe_agrees_with_the_list(): void
    {
        $lead = $this->lead($this->a);
        DB::table('leads')->where('id', $lead->id)->update(['automation_state' => 'handed_off', 'handed_off_at' => null]);
        $this->asTenant($this->a['tenant'], fn () => LeadActivity::create(['lead_id' => $lead->id, 'type' => ActivityType::HandedOff, 'description' => 'سلّمته الأتمتة']));

        $preview = $this->preview($this->a, 'counts');
        $this->assertSame([], $preview['meta']['parity']['differ'], 'a count and the list behind it are one predicate');
        $this->assertSame($lead->uuid, $preview['items'][0]['key']);

        $this->apply($this->a, 'counts', [$lead->uuid])->assertOk();
        $this->assertNotNull($lead->fresh()->handed_off_at);
    }

    public function test_one_workspace_cannot_see_apply_or_undo_another_workspaces_repairs(): void
    {
        $mine = $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'حملة أ']]);
        $theirs = $this->lead($this->b, ['provider_payload' => ['Campaign Name' => 'حملة ب']]);

        $this->assertSame([$mine->uuid], array_column($this->preview($this->a, 'attribution')['items'], 'key'));
        $this->assertSame([$theirs->uuid], array_column($this->preview($this->b, 'attribution')['items'], 'key'));

        // B holds A's exact uuid and still cannot write to it.
        $result = $this->apply($this->b, 'attribution', [$mine->uuid])->assertOk()->json('data');
        $this->assertSame([], $result['applied']);
        $this->assertNull($mine->fresh()->campaign_name);

        $this->apply($this->a, 'attribution', [$mine->uuid])->assertOk();
        $record = DataRepair::withoutGlobalScopes()->first();

        $this->actingAs($this->b['admin'])->getJson('/api/v1/data-quality/repairs/applied')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->b['admin'])->postJson("/api/v1/data-quality/repairs/applied/{$record->uuid}/undo")->assertNotFound();
        $this->assertSame('حملة أ', $mine->fresh()->campaign_name);
        $this->assertNull($theirs->fresh()->campaign_name);
    }

    public function test_a_rep_may_not_apply_or_undo_and_an_unknown_kind_is_not_found(): void
    {
        $lead = $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'حملة']]);
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($rep)->postJson('/api/v1/data-quality/repairs/attribution/apply', ['keys' => [$lead->uuid]])->assertForbidden();
        $this->assertNull($lead->fresh()->campaign_name);
        $this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality/repairs/nothing')->assertNotFound();
    }
}
