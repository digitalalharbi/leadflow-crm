<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Leads\DuplicateFinder;
use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\LeadMerger;
use App\Enums\IntegrationProvider;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Project;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * One person, one contact; one opportunity per project. A phone written five ways is one contact, the same phone in two
 * projects is two opportunities, and nothing crosses a workspace.
 */
class ContactsOpportunitiesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private Project $p1;

    private Project $p2;

    protected function setUp(): void
    {
        parent::setUp();

        // Listeners are not under test, and a queued listener's event cannot be rebuilt on PHP 8.3 (CI runs 8.4).
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class]);
        $this->a = $this->provisionTenant('Contacts A');
        $this->b = $this->provisionTenant('Contacts B');
        $this->p1 = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'برج الأفق']));
        $this->p2 = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'واحة النرجس']));
    }

    private function arrive(array $t, array $data, ?Project $project = null, IntegrationProvider $provider = IntegrationProvider::GenericWebhook)
    {
        if ($project !== null) {
            $data['project_id'] = $project->id;
        }

        return app(LeadIngestionService::class)->ingest($t['tenant'], IncomingLead::fromArray($provider, $data));
    }

    public function test_a_saudi_phone_written_five_ways_is_one_contact_and_one_lead(): void
    {
        foreach (['0512345678', '512345678', '966512345678', '+966 51 234 5678', '٠٥١٢٣٤٥٦٧٨'] as $phone) {
            $this->arrive($this->a, ['full_name' => 'سعود', 'phone' => $phone], $this->p1);
        }

        $this->asTenant($this->a['tenant'], function () {
            $this->assertSame(1, Contact::count());
            $this->assertSame(1, Lead::count());
            $this->assertSame(Contact::first()->id, Lead::first()->contact_id);
            $this->assertSame('+966512345678', Contact::first()->phone_normalized);
        });
    }

    public function test_the_same_phone_in_two_projects_is_one_contact_and_two_opportunities(): void
    {
        $first = $this->arrive($this->a, ['full_name' => 'نورة', 'phone' => '0559876543'], $this->p1);
        $second = $this->arrive($this->a, ['full_name' => 'نورة', 'phone' => '+966559876543'], $this->p2);

        $this->assertFalse($second->isDuplicate(), 'a second project is a second opportunity, not a re-engagement');
        $this->assertNotSame($first->lead->id, $second->lead->id);

        $this->asTenant($this->a['tenant'], function () use ($first, $second) {
            $this->assertSame(1, Contact::count());
            $this->assertSame(2, Lead::count());
            $this->assertSame($first->lead->fresh()->contact_id, $second->lead->fresh()->contact_id);
            $this->assertSame([$this->p1->id, $this->p2->id], Lead::orderBy('id')->pluck('project_id')->all());
        });
    }

    public function test_the_same_phone_again_in_the_same_project_still_re_engages_and_counts_once(): void
    {
        $this->arrive($this->a, ['phone' => '0559876543'], $this->p1);
        $this->arrive($this->a, ['phone' => '0559876543'], $this->p2);
        $again = $this->arrive($this->a, ['phone' => '966559876543'], $this->p2);

        $this->assertTrue($again->isDuplicate());
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => Lead::count()));
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => Lead::where('project_id', $this->p2->id)->value('re_engaged_count')));
    }

    public function test_an_unplaced_lead_is_continued_by_the_first_project_that_claims_it_and_never_forked(): void
    {
        $loose = $this->arrive($this->a, ['phone' => '0551112222']);
        $claimed = $this->arrive($this->a, ['phone' => '0551112222'], $this->p1);

        $this->assertTrue($claimed->isDuplicate());
        $this->assertSame($loose->lead->id, $claimed->lead->id);
        $this->assertSame($this->p1->id, $claimed->lead->fresh()->project_id);
    }

    public function test_the_database_still_refuses_two_opportunities_for_one_person_in_one_project(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '0553334444'], $this->p1)->lead;

        $this->expectException(QueryException::class);
        $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'x', 'phone' => '0553334444', 'phone_normalized' => $lead->phone_normalized, 'project_id' => $this->p1->id]));
    }

    public function test_people_and_opportunities_are_different_numbers(): void
    {
        $this->arrive($this->a, ['phone' => '0551000001'], $this->p1);
        $this->arrive($this->a, ['phone' => '0551000001'], $this->p2);
        $this->arrive($this->a, ['phone' => '0551000002'], $this->p1);

        $counts = $this->asTenant($this->a['tenant'], fn () => LeadCounters::peopleCounts(Lead::query()));
        $this->assertSame(['opportunities' => 3, 'people' => 2, 'unlinked' => 0, 'multi_project_people' => 1], $counts);
    }

    public function test_another_project_is_not_offered_as_a_duplicate_but_is_listed_as_a_related_opportunity(): void
    {
        $one = $this->arrive($this->a, ['phone' => '0551000003'], $this->p1)->lead;
        $two = $this->arrive($this->a, ['phone' => '0551000003'], $this->p2)->lead;

        $this->asTenant($this->a['tenant'], function () use ($one, $two) {
            $finder = app(DuplicateFinder::class);
            $this->assertCount(0, $finder->for($one->fresh()));
            $related = $finder->relatedOpportunities($one->fresh());
            $this->assertCount(1, $related);
            $this->assertSame($two->uuid, $related->first()['id']);
        });
    }

    public function test_merge_preview_shows_what_follows_and_warns_across_projects_and_merging_needs_confirmation(): void
    {
        $keep = $this->arrive($this->a, ['phone' => '0551000004', 'email' => 'x@y.co'], $this->p1)->lead;
        $dup = $this->arrive($this->a, ['phone' => '0551000004'], $this->p2)->lead;
        Sanctum::actingAs($this->a['admin']);

        $this->postJson("/api/v1/leads/{$keep->uuid}/merge/preview", ['duplicate_id' => $dup->uuid])->assertOk()
            ->assertJsonPath('data.cross_project', true)->assertJsonPath('data.same_person', true)
            ->assertJsonPath('data.duplicate.id', $dup->uuid);
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => Lead::count()), 'a preview changes nothing');

        $this->postJson("/api/v1/leads/{$keep->uuid}/merge", ['duplicate_id' => $dup->uuid])->assertStatus(422);
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => Lead::count()));

        $this->postJson("/api/v1/leads/{$keep->uuid}/merge", ['duplicate_id' => $dup->uuid, 'confirm_cross_project' => true])->assertOk();
        $this->asTenant($this->a['tenant'], function () use ($keep) {
            $this->assertSame(1, Lead::count());
            $this->assertSame(1, Contact::count());
            $this->assertSame(Contact::first()->id, $keep->fresh()->contact_id);
        });
    }

    public function test_merging_two_contacts_leaves_one_person(): void
    {
        $keep = $this->arrive($this->a, ['phone' => '0551000005'], $this->p1)->lead;
        $dup = $this->arrive($this->a, ['phone' => '0551000006'], $this->p1)->lead;

        $this->asTenant($this->a['tenant'], function () use ($keep, $dup) {
            $this->assertSame(2, Contact::count());
            app(LeadMerger::class)->merge($keep->fresh(), $dup->fresh(), $this->a['admin']);
            $this->assertSame(1, Contact::count());
        });
    }

    public function test_changing_a_phone_or_project_cannot_make_a_second_opportunity_in_one_project(): void
    {
        $one = $this->arrive($this->a, ['phone' => '0551000007'], $this->p1)->lead;
        $two = $this->arrive($this->a, ['phone' => '0551000007'], $this->p2)->lead;
        Sanctum::actingAs($this->a['admin']);

        $this->patchJson("/api/v1/leads/{$two->uuid}", ['project_id' => $this->p1->uuid])->assertStatus(422)->assertJsonValidationErrors('project_id');
        $this->assertSame($this->p2->id, $two->fresh()->project_id);
        $this->assertSame($this->p1->id, $one->fresh()->project_id);
    }

    public function test_the_link_command_previews_then_links_old_leads_without_merging_or_moving_any(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '0551000008'], $this->p1)->lead;
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            Lead::query()->whereKey($lead->id)->update(['contact_id' => null]);
            Contact::query()->delete();
        });

        $this->artisan('leadflow:contacts-link', ['--tenant' => $this->a['tenant']->slug])->assertSuccessful();
        $this->assertNull($lead->fresh()->contact_id, 'a preview writes nothing');

        $this->artisan('leadflow:contacts-link', ['--tenant' => $this->a['tenant']->slug, '--apply' => true])->assertSuccessful();
        $this->assertNotNull($lead->fresh()->contact_id);
        $this->assertSame($this->p1->id, $lead->fresh()->project_id);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => Lead::count()));
    }

    public function test_another_workspace_never_shares_a_contact_or_sees_one(): void
    {
        $this->arrive($this->a, ['phone' => '0551000009'], $this->p1);
        $inB = $this->arrive($this->b, ['phone' => '0551000009']);

        $this->assertTrue($inB->wasAccepted());
        $this->assertFalse($inB->isDuplicate(), 'the same number in another workspace is a different person');
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => Contact::count()));
        $this->assertSame(1, $this->asTenant($this->b['tenant'], fn () => Contact::count()));
        $this->assertNotSame($this->asTenant($this->a['tenant'], fn () => Contact::first()->id), $this->asTenant($this->b['tenant'], fn () => Contact::first()->id));

        $leadA = $this->asTenant($this->a['tenant'], fn () => Lead::first());
        Sanctum::actingAs($this->b['admin']);
        $this->getJson("/api/v1/leads/{$leadA->uuid}/opportunities")->assertNotFound();
        $this->postJson("/api/v1/leads/{$leadA->uuid}/merge/preview", ['duplicate_id' => $inB->lead->uuid])->assertNotFound();
    }

    public function test_the_opportunities_read_lists_only_this_persons_other_leads_in_this_workspace(): void
    {
        $one = $this->arrive($this->a, ['phone' => '0551000021'], $this->p1);
        $two = $this->arrive($this->a, ['phone' => '+966 55 100 0021'], $this->p2);
        $this->arrive($this->a, ['phone' => '0551000022'], $this->p2);   // someone else
        $this->arrive($this->b, ['phone' => '0551000021']);              // the same number elsewhere is another person

        Sanctum::actingAs($this->a['admin']);
        $list = $this->getJson("/api/v1/leads/{$one->lead->uuid}/opportunities")->assertOk()->json('data.opportunities');

        $this->assertCount(1, $list);
        $this->assertSame($two->lead->uuid, $list[0]['id']);
        $this->assertSame('واحة النرجس', $list[0]['project']);
    }
}
