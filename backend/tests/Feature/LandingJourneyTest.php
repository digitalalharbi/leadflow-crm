<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormSchema;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The journey of one press of the button, written by the server: attempt → validated → accepted | duplicate | rejected. A browser may say it
 * tried; it may never say the lead was kept. Tenant isolation: `test_a_rivals_page_never_writes_into_this_workspaces_trail`.
 */
class LandingJourneyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private TrackingLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Journey Co');
        $this->rival = $this->provisionTenant('Rival Journey Co');
        $this->makeUser($this->t['tenant']);
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع الاختبار']));
        $form = $this->asTenant($this->t['tenant'], fn () => LandingForm::create([
            'project_id' => $project->id, 'name' => 'نموذج', 'status' => 'published', 'headline' => 'سجّل', 'cta_label' => 'أرسل', 'consent_required' => true,
            'fields' => app(FormSchema::class)->normalize([
                ['key' => 'name', 'type' => 'text', 'label' => 'الاسم', 'required' => true, 'mapping' => 'lead.full_name'],
                ['key' => 'mobile', 'type' => 'phone', 'label' => 'الجوال', 'required' => true, 'mapping' => 'lead.phone'],
            ]),
        ]));
        $this->link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create([
            'token' => 'jrny'.random_int(100000, 999999), 'name' => 'إعلان', 'channel' => 'snapchat', 'mode' => 'landing', 'landing_form_id' => $form->id,
            'project_id' => $project->id, 'utm_source' => 'snapchat', 'utm_campaign' => 'dec_test',
        ]));
    }

    private function submit(array $body = [])
    {
        return $this->postJson('/api/v1/public/landing/'.$this->link->token.'/submit', $body + [
            'submission_id' => (string) str()->uuid(), 'consent' => true, 'answers' => ['name' => 'عميل تجريبي', 'mobile' => '0551234567'],
            'visitor_id' => 'v_'.str_repeat('a', 20), 'session_id' => 's_'.str_repeat('b', 20),
        ]);
    }

    /** The journey only: `lead_created` is written by the lead's own listener, in whichever queue mode runs, so it is not part of the order under test. */
    private function types(?int $tenantId = null): array
    {
        return TrackingEvent::withoutGlobalScopes()->where('tenant_id', $tenantId ?? $this->t['tenant']->id)->where('event_type', '!=', 'lead_created')->orderBy('id')->pluck('event_type')->all();
    }

    public function test_a_good_submit_is_attempt_then_validated_then_accepted_and_keeps_the_campaign_context(): void
    {
        $this->submit()->assertOk();

        $this->assertSame(['form_submit_attempt', 'form_validated', 'form_submit', 'lead_accepted'], $this->types());
        $accepted = TrackingEvent::withoutGlobalScopes()->where('event_type', 'lead_accepted')->firstOrFail();
        $this->assertNotNull($accepted->lead_id);
        $this->assertSame($this->link->id, $accepted->tracking_link_id);
        $this->assertSame('snapchat', $accepted->utm_source);
        $this->assertSame('dec_test', $accepted->utm_campaign);
        $this->assertSame('s_'.str_repeat('b', 20), $accepted->session_id);
        $this->assertFalse($accepted->meta['duplicate_customer']);
    }

    public function test_a_refused_answer_is_a_rejection_that_names_the_field_and_never_what_was_typed(): void
    {
        $this->submit(['answers' => ['name' => 'سر خاص جدا', 'mobile' => '123']])->assertUnprocessable();

        $this->assertSame(['form_submit_attempt', 'form_rejected'], $this->types());
        $rejected = TrackingEvent::withoutGlobalScopes()->where('event_type', 'form_rejected')->firstOrFail();
        $this->assertSame('validation', $rejected->meta['reason']);
        $this->assertSame(['mobile'], $rejected->meta['fields']);
        $this->assertStringNotContainsString('سر خاص', json_encode($rejected->meta, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_a_missing_consent_is_a_rejection_and_makes_nothing(): void
    {
        $this->submit(['consent' => false])->assertUnprocessable();

        $rejected = TrackingEvent::withoutGlobalScopes()->where('event_type', 'form_rejected')->firstOrFail();
        $this->assertSame('consent', $rejected->meta['reason']);
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_a_double_tap_is_one_accepted_one_duplicate_and_one_lead(): void
    {
        $id = (string) str()->uuid();
        $this->submit(['submission_id' => $id])->assertOk()->assertJsonPath('data.duplicate', false);
        $this->submit(['submission_id' => $id])->assertOk()->assertJsonPath('data.duplicate', true);
        $this->submit(['submission_id' => $id])->assertOk()->assertJsonPath('data.duplicate', true);

        $types = $this->types();
        $this->assertSame(1, count(array_keys($types, 'lead_accepted')));
        $this->assertSame(1, count(array_keys($types, 'form_duplicate')), 'a replay is counted once however many times it is tapped');
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
    }

    public function test_the_same_person_with_a_new_submission_is_accepted_as_the_known_customer(): void
    {
        $this->submit()->assertOk();
        $this->submit()->assertOk();

        $this->assertSame(1, Lead::withoutGlobalScopes()->count(), 'one customer is one lead');
        $accepted = TrackingEvent::withoutGlobalScopes()->where('event_type', 'lead_accepted')->orderBy('id')->get();
        $this->assertCount(2, $accepted);
        $this->assertTrue($accepted[1]->meta['duplicate_customer']);
        $this->assertSame($accepted[0]->lead_id, $accepted[1]->lead_id);
    }

    public function test_a_bot_is_counted_as_spam_and_makes_no_lead(): void
    {
        $this->submit(['website' => 'http://spam.example'])->assertOk();

        $this->assertSame(['form_submit_attempt', 'form_rejected'], $this->types());
        $this->assertSame('spam', TrackingEvent::withoutGlobalScopes()->where('event_type', 'form_rejected')->value('meta')['reason'] ?? null);
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_a_page_can_only_say_it_tried_never_that_the_lead_was_kept(): void
    {
        foreach (['form_submit', 'lead_accepted', 'form_validated', 'form_rejected', 'form_duplicate'] as $claim) {
            $this->postJson('/api/v1/track/'.$this->link->token, ['event' => $claim, 'visitor_id' => 'v_'.str_repeat('c', 20)])->assertStatus($claim === 'form_submit' ? 204 : 422);
        }

        // The old spelling an embedded script may still use counts as an attempt, and is never a conversion.
        $this->assertSame(['form_submit_attempt'], $this->types());
    }

    public function test_a_rivals_page_never_writes_into_this_workspaces_trail(): void
    {
        $this->submit()->assertOk();

        $this->assertSame([], $this->types($this->rival['tenant']->id));
        $this->assertSame(0, TrackingEvent::withoutGlobalScopes()->where('tenant_id', $this->rival['tenant']->id)->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->rival['tenant']->id)->count());
    }
}
