<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use App\Services\Leads\PhoneNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The records that repeat a number, as a list a rep can read: only what that person may open, found by the
 * normalised number (never by a name), read-only, and inside one workspace.
 */
class SameNumberTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Same Co');
    }

    private function lead(array $attributes = [], ?array $tenant = null): Lead
    {
        $tenant ??= $this->t;

        return $this->asTenant($tenant['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل', 'phone' => '0512345678', 'phone_normalized' => '+966512345678', 'status' => 'new',
        ], $attributes)));
    }

    /** One number is one lead per project (a unique index), so a repeat is another project's record or a legacy row. */
    private function project(string $name, ?array $tenant = null): int
    {
        return $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => Project::create(['name' => $name])->id);
    }

    private function same(Lead $lead, $user)
    {
        return $this->actingAs($user)->getJson("/api/v1/leads/{$lead->uuid}/same-number");
    }

    public function test_a_number_written_five_ways_is_one_number_in_the_list(): void
    {
        $normalizer = new PhoneNormalizer;
        $lead = $this->lead();
        $ways = ['0512345678', '512345678', '966512345678', '+966 51 234 5678', '٠٥١٢٣٤٥٦٧٨'];
        $ids = [];

        foreach ($ways as $raw) {
            $normalized = $normalizer->normalize($raw);
            $this->assertSame('+966512345678', $normalized, $raw);
            $ids[] = $this->lead(['phone' => $raw, 'phone_normalized' => $normalized, 'full_name' => 'نسخة '.count($ids), 'project_id' => $this->project('P'.count($ids))])->uuid;
        }

        $res = $this->same($lead, $this->t['admin'])->assertOk();

        $this->assertSame(5, $res->json('data.total'));
        $this->assertEqualsCanonicalizing($ids, array_column($res->json('data.items'), 'id'));
        $this->assertTrue($res->json('data.can_merge'));
        foreach ($res->json('data.items') as $item) {
            $this->assertContains('phone', $item['reasons']);
        }
    }

    public function test_a_different_number_or_the_same_name_is_not_listed(): void
    {
        $lead = $this->lead(['full_name' => 'محمد العتيبي']);
        $this->lead(['full_name' => 'محمد العتيبي', 'phone' => '0500000010', 'phone_normalized' => '+966500000010']);

        $this->same($lead, $this->t['admin'])->assertOk()->assertJsonPath('data.total', 0)->assertJsonPath('data.items', []);
    }

    public function test_a_rep_reads_only_the_records_they_may_open_and_cannot_merge(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $other = $this->makeUser($this->t['tenant'], Role::Sales);
        $mine = $this->lead(['assigned_to' => $rep->id]);
        $mineToo = $this->lead(['assigned_to' => $rep->id, 'full_name' => 'ثاني', 'project_id' => $this->project('A')]);
        $theirs = $this->lead(['assigned_to' => $other->id, 'full_name' => 'زميل', 'project_id' => $this->project('B')]);

        $res = $this->same($mine, $rep)->assertOk();

        $this->assertSame([$mineToo->uuid], array_column($res->json('data.items'), 'id'));
        $this->assertSame(1, $res->json('data.total'));
        $this->assertFalse($res->json('data.can_merge'));
        $this->assertStringNotContainsString($theirs->uuid, json_encode($res->json()));
        // A colleague's lead is not the rep's to open, so the list is not either.
        $this->same($theirs, $rep)->assertForbidden();
    }

    public function test_another_workspace_never_appears_and_cannot_be_asked_about(): void
    {
        $b = $this->provisionTenant('Other Co');
        $lead = $this->lead();
        $foreign = $this->lead([], $b);

        $this->same($lead, $this->t['admin'])->assertOk()->assertJsonPath('data.total', 0);
        $this->same($foreign, $this->t['admin'])->assertNotFound();
    }

    public function test_a_legacy_record_with_no_name_or_normalised_number_still_answers(): void
    {
        $legacy = $this->lead(['full_name' => '', 'phone' => '0512345678', 'phone_normalized' => null]);
        $this->lead(['full_name' => 'جديد', 'project_id' => $this->project('N')]);

        $res = $this->same($legacy, $this->t['admin'])->assertOk();

        $this->assertSame(1, $res->json('data.total'));
    }
}
