<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Contact;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The customer screen states numbers: how many other opportunities the person has, and how many entries each journey filter holds.
 * Each must equal the list it opens. The opportunities title used to count only the first twenty rows it showed.
 */
class Customer360NumbersEqualTheirListsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class, LeadStageChanged::class, LeadWon::class]);
    }

    /** @return array{0:Lead,1:Contact} the first lead of one person, plus the person */
    private function person(array $t, int $others, ?int $ownerOfOthers = null): array
    {
        return $this->asTenant($t['tenant'], function () use ($t, $others, $ownerOfOthers) {
            $contact = Contact::create(['display_name' => 'شخص', 'phone_normalized' => '+9665'.self::uniqueDigits(8)]);
            $make = fn (?int $owner) => tap(Lead::create(['full_name' => 'فرصة', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $owner ?? $t['admin']->id]),
                fn (Lead $l) => DB::table('leads')->where('id', $l->id)->update(['contact_id' => $contact->id]));
            $first = $make(null);

            for ($i = 0; $i < $others; $i++) {
                $make($ownerOfOthers && $i % 2 === 0 ? $ownerOfOthers : null);
            }

            return [$first->fresh(), $contact];
        });
    }

    public function test_the_opportunities_title_counts_every_one_the_viewer_may_open_not_only_the_rows_shown(): void
    {
        $a = $this->provisionTenant('C360 A');
        [$lead] = $this->person($a, 22);

        $json = $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/opportunities")->assertOk()->json('data');

        $this->assertSame(22, $json['total']);
        $this->assertCount(20, $json['opportunities']);
        $this->assertSame(22, $this->asTenant($a['tenant'], fn () => Lead::where('contact_id', $lead->contact_id)->where('id', '!=', $lead->id)->count()));
    }

    public function test_a_rep_is_told_only_about_what_they_can_open_and_another_workspace_sees_none(): void
    {
        $a = $this->provisionTenant('C360 B');
        $b = $this->provisionTenant('C360 C');
        $rep = $this->makeUser($a['tenant']);
        [$lead] = $this->person($a, 5, $rep->id);
        [$foreign] = $this->person($b, 3);

        // Opened by the admin, who owns the first lead and sees all five; the rep owns three of the five (rows 0, 2, 4).
        $admin = $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/opportunities")->assertOk()->json('data');
        $this->assertSame(5, $admin['total']);
        $this->assertCount(5, $admin['opportunities']);

        $repOwn = $this->asTenant($a['tenant'], fn () => Lead::where('contact_id', $lead->contact_id)->where('assigned_to', $rep->id)->first());
        $seen = $this->actingAs($rep)->getJson("/api/v1/leads/{$repOwn->uuid}/opportunities")->assertOk()->json('data');
        $this->assertSame($seen['total'], count($seen['opportunities']));
        $this->assertSame(2, $seen['total']);   // the other two the rep owns; the admin's three are not theirs to open

        $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$foreign->uuid}/opportunities")->assertNotFound();
        $this->assertSame(3, $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$foreign->uuid}/opportunities")->json('data.total'));
    }

    public function test_every_journey_filter_count_equals_the_entries_it_filters(): void
    {
        $a = $this->provisionTenant('C360 D');
        [$lead] = $this->person($a, 0);

        $this->actingAs($a['admin']);
        $this->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'appointment', 'decision_reason' => 'سبب'])->assertOk();
        $this->postJson("/api/v1/leads/{$lead->uuid}/notes", ['body' => 'ملاحظة'])->assertSuccessful();

        $data = $this->getJson("/api/v1/leads/{$lead->uuid}/journey")->assertOk()->json('data');
        $this->assertNotEmpty($data['entries']);
        $this->assertSame(count($data['entries']), array_sum($data['counts']));
        foreach ($data['counts'] as $kind => $count) {
            $this->assertSame($count, count(array_filter($data['entries'], fn ($e) => $e['kind'] === $kind)), $kind);
        }
    }
}
