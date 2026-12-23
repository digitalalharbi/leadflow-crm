<?php

namespace Tests\Feature;

use App\Jobs\RunScheduledAction;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadSourceEvent;
use App\Models\LostReason;
use App\Models\MessageTemplate;
use App\Models\Project;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The customer's whole road, over HTTP, with fake providers only (no real platform and no real
 * customer is ever contacted):
 *
 *   an ad platform's lead-form payload (Meta, Snapchat, TikTok) -> ingestion and de-duplication
 *   (one phone in five spellings is one lead) -> campaign / ad set / ad -> automatic assignment ->
 *   the owner told -> first contact (fake WhatsApp, fake mailer) -> the customer answers and the
 *   reply is in the unified inbox -> qualification -> stage moves -> won, and lost with its reason
 *   -> the same numbers on the dashboard, the leads list, the funnel, the platform report and a
 *   shared live report link.
 *
 * Tenant isolation: test_a_second_workspace_sees_none_of_the_journey runs the same road in
 * workspace A and then reads every one of those surfaces as workspace B.
 */
class CustomerJourneyProofTest extends TestCase
{
    use RefreshDatabase;

    private const APP_SECRET = 'journey-app-secret';

    private const PHONE_ID = '1555000777';

    private array $a;

    private array $b;

    private array $keys = [];

    private $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        // The journey's waiting steps are queued with a delay; the sync queue would run them at once.
        Queue::fake([RunScheduledAction::class]);
        $this->mailer = $this->fakeMailer(true);

        $this->a = $this->provisionTenant('Journey Proof A');
        $this->a['rep'] = $this->makeUser($this->a['tenant']);
        $this->a['tenant']->settings->forceFill(['assignment_mode' => 'round_robin'])->save();
        $this->b = $this->provisionTenant('Journey Proof B');
        $this->b['rep'] = $this->makeUser($this->b['tenant']);

        $this->asTenant($this->a['tenant'], function () {
            Project::create(['name' => 'النرجس']);
            Integration::create([
                'provider' => 'whatsapp', 'name' => 'WhatsApp Business', 'status' => Integration::CONNECTED,
                'config' => ['phone_number_id' => self::PHONE_ID, 'business_account_id' => '900900'],
                'credentials' => ['access_token' => 'token', 'verify_token' => 'v', 'app_secret' => self::APP_SECRET],
                'is_active' => true,
            ]);

            MessageTemplate::where('channel', 'whatsapp')->whereIn('purpose', ['welcome', 'reminder', 'qualification', 'nurture'])->update(['meta_template_name' => 'welcome_v1', 'meta_language' => 'ar', 'meta_parameters' => []]);

            foreach (['meta', 'snapchat', 'tiktok'] as $provider) {
                $integration = Integration::create(['provider' => $provider, 'name' => ucfirst($provider), 'status' => Integration::CONNECTED, 'is_active' => true]);
                [$endpoint, $secret] = WebhookEndpoint::issue($integration->id, $provider);
                $this->keys[$provider] = [$endpoint->key, $secret];
            }
        });

        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);
    }

    /** What each platform's lead form posts. They do not agree on a single field name. */
    private function payload(string $provider, string $phone, string $name = 'سعد العتيبي', array $extra = []): array
    {
        return $extra + match ($provider) {
            'meta' => [
                'id' => 'lg-'.md5($name.$phone), 'platform' => 'fb', 'campaign_id' => 'm-100', 'campaign_name' => 'النرجس — ميتا',
                'adset_name' => 'الرياض 25-45', 'ad_id' => 'm-ad-1', 'ad_name' => 'فيديو الواجهة', 'form_id' => 'f-1',
                'field_data' => [['name' => 'full_name', 'values' => [$name]], ['name' => 'phone_number', 'values' => [$phone]], ['name' => 'email', 'values' => ['lead'.substr(md5($phone), 0, 6).'@example.com']]],
            ],
            'snapchat' => [
                'lead_id' => 's-'.md5($name.$phone), 'campaign_name' => 'النرجس — سناب', 'ad_squad_id' => 'sq-7', 'ad_squad_name' => 'سناب الرياض',
                'ad_name' => 'سناب فيديو', 'name' => $name, 'phone_number' => $phone,
            ],
            'tiktok' => [
                'lead_id' => 't-'.md5($name.$phone), 'campaign_name' => 'النرجس — تيك توك', 'adgroup_id' => 'tg-3', 'adgroup_name' => 'تيك توك واسع',
                'ad_id' => 'tt-ad-9', 'name' => $name, 'mobile' => $phone,
            ],
        };
    }

    private function arrive(string $provider, string $phone, string $name = 'سعد العتيبي', array $extra = [])
    {
        [$key, $secret] = $this->keys[$provider];

        return $this->withHeader('X-Webhook-Secret', $secret)
            ->postJson("/api/v1/integrations/webhooks/{$key}/leads", $this->payload($provider, $phone, $name, $extra))
            ->assertSuccessful();
    }

    private function lead(string $e164): Lead
    {
        return $this->asTenant($this->a['tenant'], fn () => Lead::where('phone_normalized', $e164)->firstOrFail());
    }

    private function reply(string $from, string $text, string $id)
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '900900', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '966500000001', 'phone_number_id' => self::PHONE_ID],
            'contacts' => [['profile' => ['name' => 'عميل'], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]], JSON_UNESCAPED_UNICODE);

        return $this->call('POST', '/api/v1/integrations/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, self::APP_SECRET),
        ], $raw);
    }

    /** The one road, run in workspace A. Five people: won, qualified, untouched, lost, in negotiation. */
    private function runTheJourney(): void
    {
        // One person, five spellings, three platforms: Meta first.
        $this->arrive('meta', '0551234567');
        foreach ([['snapchat', '551234567'], ['tiktok', '966551234567'], ['meta', '+966 55 123 4567'], ['snapchat', '٠٥٥١٢٣٤٥٦٧']] as [$provider, $phone]) {
            $this->arrive($provider, $phone);
        }
        $this->arrive('snapchat', '0559876543', 'ناصر الدوسري');
        $this->arrive('tiktok', '0551112233', 'فهد القحطاني');
        $this->arrive('meta', '0554445566', 'خالد الشمري');
        $this->arrive('tiktok', '0553332211', 'منصور الغامدي');

        // The customers answer on WhatsApp.
        $this->reply('966551234567', 'نعم مهتم، متى أقدر أزور المشروع؟', 'wamid.reply.1')->assertSuccessful();
        $this->reply('966559876543', 'أبغى التفاصيل', 'wamid.reply.2')->assertSuccessful();

        $one = $this->lead('+966551234567');
        $two = $this->lead('+966559876543');
        $lost = $this->lead('+966554445566');
        $deal = $this->lead('+966553332211');
        $as = fn () => $this->actingAs($this->a['admin']);

        // Qualification, then the stages.
        $as()->patchJson("/api/v1/leads/{$one->uuid}/qualification", ['purchase_timeline' => 'within_month', 'budget_min' => 800000, 'budget_max' => 1200000, 'payment_method' => 'cash'])->assertSuccessful();
        foreach (['contacted', 'qualified', 'appointment'] as $status) {
            $as()->postJson("/api/v1/leads/{$one->uuid}/status", ['status' => $status])->assertSuccessful();
        }
        $as()->postJson("/api/v1/leads/{$one->uuid}/status", ['status' => 'won', 'deal_value' => 950000])->assertSuccessful();
        foreach (['contacted', 'qualified'] as $status) {
            $as()->postJson("/api/v1/leads/{$two->uuid}/status", ['status' => $status])->assertSuccessful();
        }
        // Moved straight to negotiation with no appointment row and no interest recorded: a rep's shortcut.
        $as()->postJson("/api/v1/leads/{$deal->uuid}/status", ['status' => 'negotiation'])->assertSuccessful();

        // Lost always needs its reason.
        $reason = $this->asTenant($this->a['tenant'], fn () => LostReason::first());
        $as()->postJson("/api/v1/leads/{$lost->uuid}/status", ['status' => 'lost'])->assertStatus(422);
        $as()->postJson("/api/v1/leads/{$lost->uuid}/status", ['status' => 'lost', 'lost_reason_id' => $reason->uuid])->assertSuccessful();
    }

    public function test_an_ad_platform_lead_travels_the_whole_road(): void
    {
        $this->arrive('meta', '0551234567');
        $lead = $this->lead('+966551234567');

        // Attribution: platform, campaign, ad set and ad all landed as rows, not just strings.
        $this->assertSame('facebook', $lead->platform);
        $this->assertNotNull($lead->campaign_ref_id);
        $this->assertNotNull($lead->ad_set_ref_id);
        $this->assertNotNull($lead->ad_ref_id);
        $this->assertNotNull($lead->assigned_to, 'round robin hands it to someone');

        // The owner is told, and the first contact went out by itself over the fake providers.
        $told = $this->asTenant($this->a['tenant'], fn () => DatabaseNotification::where('notifiable_id', $lead->assigned_to)->get()
            ->filter(fn ($n) => ($n->data['lead_id'] ?? null) === $lead->uuid && ($n->data['type'] ?? '') === 'lead_assigned')->count());
        $this->assertSame(1, $told, 'the owner is told once');
        $sent = $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->where('direction', 'outbound')->get());
        $this->assertTrue($sent->contains(fn ($m) => ($m->channel->value ?? $m->channel) === 'whatsapp'), 'no WhatsApp went');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
        $this->assertNotEmpty($this->mailer->sent, 'no email went');
        $this->assertNotNull($lead->fresh()->first_contact_at);
    }

    public function test_one_phone_in_five_spellings_on_three_platforms_is_one_lead_with_the_first_touch_kept(): void
    {
        $this->runTheJourney();

        $this->asTenant($this->a['tenant'], function () {
            $this->assertSame(5, Lead::count(), 'five people, not eight arrivals');
            $one = Lead::where('phone_normalized', '+966551234567')->firstOrFail();
            $this->assertSame('facebook', $one->platform, 'the first touch stays the lead\'s platform');
            $events = LeadSourceEvent::where('lead_id', $one->id)->orderBy('id')->get();
            $this->assertCount(5, $events, 'every arrival is kept as a source event');
            $this->assertSame(['facebook', 'snapchat', 'tiktok', 'facebook', 'snapchat'], $events->pluck('platform')->map(fn ($p) => $p->value ?? $p)->all());
            $this->assertSame([false, true, true, true, true], $events->pluck('was_duplicate')->all());
        });
    }

    public function test_the_customers_reply_is_in_the_unified_inbox_until_somebody_answers(): void
    {
        $this->runTheJourney();
        $one = $this->lead('+966551234567');

        $awaiting = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?awaiting=1')->assertOk()->json('data');
        $names = collect($awaiting)->pluck('lead.full_name')->all();
        $this->assertEqualsCanonicalizing(['سعد العتيبي', 'ناصر الدوسري'], $names);
        $this->assertTrue(collect($awaiting)->every(fn ($i) => $i['direction'] === 'inbound' && $i['awaiting_reply'] === true));

        // One conversation per lead, whatever the channel.
        $all = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?per_page=100')->assertOk()->json('data');
        $this->assertCount(5, $all);
        $this->assertSame(5, collect($all)->pluck('lead.id')->unique()->count());

        // The rep answers: the lead leaves the "awaiting" list.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$one->uuid}/messages", ['body' => 'أهلًا سعد، الزيارة يوم الخميس'])->assertCreated();
        $after = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?awaiting=1')->assertOk()->json('data');
        $this->assertSame(['ناصر الدوسري'], collect($after)->pluck('lead.full_name')->all());
    }

    public function test_the_same_numbers_on_the_dashboard_the_list_the_funnel_the_platform_report_and_the_shared_link(): void
    {
        $this->runTheJourney();
        $as = fn (string $url) => $this->actingAs($this->a['admin'])->getJson($url)->assertOk()->json();

        // Won, lost, open: five people.
        $dash = $as('/api/v1/dashboard')['data'];
        $this->assertSame(5, $dash['summary']['total_leads']);
        $this->assertSame(1, $dash['summary']['won']);
        $this->assertSame(1, $dash['summary']['lost']);
        $this->assertEquals(20, $dash['summary']['conversion_rate']);

        // The list behind each card has the length the card says.
        $this->assertSame(5, $as('/api/v1/leads?per_page=50')['meta']['total']);
        $this->assertSame(1, $as('/api/v1/leads?status=won')['meta']['total']);
        $this->assertSame(1, $as('/api/v1/leads?status=lost')['meta']['total']);
        $this->assertSame(2, $as('/api/v1/leads?platform=facebook')['meta']['total']);
        $this->assertSame(2, $as('/api/v1/leads?platform=tiktok')['meta']['total']);
        $this->assertSame(1, $as('/api/v1/leads?platform=snapchat')['meta']['total']);

        // One funnel, said four ways: the dashboard, the leads page, the shared report. A lead sent
        // straight to negotiation is qualified and has reached an appointment everywhere.
        $expected = ['leads' => 5, 'contacted' => 5, 'replied' => 3, 'qualified' => 3, 'appointment' => 2, 'won' => 1];
        $funnel = collect($dash['funnel'])->pluck('count', 'key');
        $this->assertSame([5, 5, 3, 3, 2, 1], [$funnel['total'], $funnel['contacted'], $funnel['replied'], $funnel['qualified'], $funnel['appointment'], $funnel['won']], 'dashboard funnel');

        $overview = $as('/api/v1/leads/overview')['data'];
        $this->assertSame(3, $overview['health']['qualified']);
        $this->assertSame(1, $overview['health']['won']);
        $this->assertEquals(950000, $overview['health']['won_value']);

        $share = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', ['name' => 'تقرير الرحلة', 'template' => 'executive'])->assertCreated()->json('data.share');
        $live = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
        $shared = collect($live['funnel'])->pluck('count', 'key');
        foreach ($expected as $key => $count) {
            $this->assertSame($count, $shared[$key], "shared report funnel: {$key}");
        }
        // The road every lead walks only narrows, however the lead got there; the visit and reservation records are
        // parallel evidence, and a won lead is never beyond any of them.
        $chain = collect(['leads', 'contacted', 'replied', 'qualified', 'interested', 'appointment'])->map(fn ($k) => $shared[$k])->all();
        $this->assertSame($chain, collect($chain)->sortDesc()->values()->all(), 'the shared funnel never widens: '.json_encode($shared));
        foreach (['appointment', 'visits', 'reservations', 'negotiation'] as $step) {
            $this->assertGreaterThanOrEqual($shared['won'], $shared[$step], "a won lead reached {$step}");
        }
        $this->assertSame(5, $live['kpis']['leads']);
        $this->assertSame(1, $live['kpis']['won']);
        $this->assertEquals(950000, $live['kpis']['revenue']);

        // The platform report, the dashboard's platform chart and the shared report's platforms agree.
        $report = $as('/api/v1/reports?type=platform')['data'];
        $this->assertSame(5, $report['totals']['total']);
        $this->assertSame(1, $report['totals']['won']);
        $this->assertSame(1, $report['totals']['lost']);
        $byPlatform = collect($report['rows'])->pluck('total', 'key');
        $this->assertSame(['facebook' => 2, 'snapchat' => 1, 'tiktok' => 2], $byPlatform->sortKeys()->all());
        $this->assertSame($byPlatform->sortKeys()->all(), collect($dash['charts']['by_platform'])->pluck('count', 'key')->sortKeys()->all());
        $sharedPlatforms = collect($live['platforms'])->pluck('leads', 'key');
        $this->assertSame(['facebook' => 2, 'snapchat' => 1, 'tiktok' => 2], $sharedPlatforms->sortKeys()->all());

        // Why it was lost is on the report, with the reason that was required.
        $reasons = $as('/api/v1/reports?type=lost_reason')['data'];
        $this->assertSame(1, $reasons['totals']['lost']);
    }

    public function test_a_second_workspace_sees_none_of_the_journey(): void
    {
        $this->runTheJourney();

        // B has its own lead, even for the very same phone number: another person in another company.
        $this->asTenant($this->b['tenant'], function () {
            $lead = Lead::create(['full_name' => 'عميل ب', 'phone_normalized' => '+966551234567', 'platform' => 'manual', 'status' => 'new', 'assigned_to' => $this->b['rep']->id]);
            $this->assertNotNull($lead->id);
        });
        $this->assertSame(5, $this->asTenant($this->a['tenant'], fn () => Lead::count()), 'a lead in B never merges into A');

        $one = $this->lead('+966551234567');
        $as = fn (string $url) => $this->actingAs($this->b['admin'])->getJson($url);

        $dash = $as('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertSame(1, $dash['summary']['total_leads']);
        $this->assertSame(0, $dash['summary']['won']);
        $this->assertSame(0, $dash['summary']['lost']);
        $this->assertSame(['facebook'], array_diff(array_column($dash['charts']['by_platform'], 'key'), ['manual']) ?: ['facebook']);
        $this->assertSame(1, $as('/api/v1/leads?per_page=50')->json('meta.total'));
        $as("/api/v1/leads/{$one->uuid}")->assertNotFound();
        $as("/api/v1/leads/{$one->uuid}/messages")->assertNotFound();

        // Not one of A's conversations, platforms, campaigns or rows of revenue.
        $this->assertSame([], $as('/api/v1/inbox')->assertOk()->json('data'));
        $platforms = collect($as('/api/v1/reports?type=platform')->assertOk()->json('data.rows'))->pluck('key')->all();
        $this->assertSame(['manual'], $platforms);
        $campaigns = collect($as('/api/v1/reports?type=campaign')->assertOk()->json('data.rows'))->pluck('label')->all();
        $this->assertNotContains('النرجس — ميتا', $campaigns);
        $this->assertEquals(0, $as('/api/v1/leads/overview')->json('data.health.won_value'));

        // A's shared link carries A's numbers only; B's own link carries B's.
        $shareA = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', ['name' => 'A', 'template' => 'executive'])->json('data.share');
        $shareB = $this->actingAs($this->b['admin'])->postJson('/api/v1/report-shares', ['name' => 'B', 'template' => 'executive'])->json('data.share');
        $this->assertSame(5, $this->getJson('/api/v1/shared/reports/'.basename($shareA['url']))->json('data.kpis.leads'));
        $liveB = $this->getJson('/api/v1/shared/reports/'.basename($shareB['url']))->assertOk()->json('data');
        $this->assertSame(1, $liveB['kpis']['leads']);
        $this->assertSame(0, $liveB['kpis']['won']);
        $this->assertNotSame('Journey Proof A', $liveB['workspace']['name']);

        // And B cannot change A's lead by guessing its id.
        $this->actingAs($this->b['admin'])->postJson("/api/v1/leads/{$one->uuid}/status", ['status' => 'contacted'])->assertNotFound();
    }
}
