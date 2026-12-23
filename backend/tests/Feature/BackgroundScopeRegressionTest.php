<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\RunMessageCampaign;
use App\Models\Company;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\Project;
use App\Models\User;
use App\Support\CompanyContext;
use App\Support\ProjectContext;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * What runs away from a request (a queued campaign, a summary mail) keeps the company and project limits the person
 * had when they asked. Tenant isolation: every row here belongs to one workspace and a second workspace's lead is
 * present throughout, so a widening would show as a foreign row as well as a sibling company's.
 */
class BackgroundScopeRegressionTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $other;

    private Company $alpha;

    private Company $beta;

    private Project $alphaProject;

    private Project $betaProject;

    private Lead $alphaLead;

    private Lead $betaLead;

    private Lead $foreignLead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMailer();
        $this->t = $this->provisionTenant('Holding');
        $this->other = $this->provisionTenant('Stranger');

        $this->asTenant($this->t['tenant'], function () {
            $this->alpha = Company::create(['name' => 'Alpha', 'is_active' => true]);
            $this->beta = Company::create(['name' => 'Beta', 'is_active' => true]);
            $this->alphaProject = Project::create(['name' => 'A', 'company_id' => $this->alpha->id]);
            $this->betaProject = Project::create(['name' => 'B', 'company_id' => $this->beta->id]);
            $this->alphaLead = $this->lead($this->alphaProject, 'Alpha Buyer', 'alpha@example.test', 1);
            $this->betaLead = $this->lead($this->betaProject, 'Beta Buyer', 'beta@example.test', 2);
        });

        $this->asTenant($this->other['tenant'], function () {
            $project = Project::create(['name' => 'Elsewhere']);
            $this->foreignLead = $this->lead($project, 'Stranger Buyer', 'stranger@example.test', 3);
        });
    }

    private function lead(Project $project, string $name, string $email, int $n): Lead
    {
        return Lead::create([
            'full_name' => $name, 'email' => $email, 'phone' => '0500000'.$n, 'phone_normalized' => '+96650000000'.$n, 'status' => 'new',
            'project_id' => $project->id, 'assigned_to' => null,
        ]);
    }

    private function manager(array $companies = [], array $projects = []): User
    {
        $user = $this->makeUser($this->t['tenant'], Role::Manager);
        $companies && $user->companies()->attach(array_map(fn (Company $c) => $c->id, $companies));

        if ($projects) {
            $user->forceFill(['all_projects' => false])->save();
            $user->projects()->attach(array_map(fn (Project $p) => $p->id, $projects));
        }

        return $user->fresh();
    }

    /**
     * The worker's moment: the request is over, so no company, project or tenant is bound, exactly as in a long-lived
     * queue process. (The test queue is synchronous, which would run the job inside the request and hide the difference.)
     */
    private function runQueuedCampaign(): void
    {
        $job = Queue::pushed(RunMessageCampaign::class)->first();
        $this->assertNotNull($job, 'Approving a campaign queues its run.');

        $this->flushHeaders();
        auth()->forgetGuards();
        app(CompanyContext::class)->clear();
        app(ProjectContext::class)->clear();
        app(TenantContext::class)->clear();

        // Not what is under test: a second lead in the batch would trip the dev-only lazy-loading guard and be skipped,
        // which would hide a widened audience behind "nothing sent".
        Model::preventLazyLoading(false);

        try {
            app()->call([$job, 'handle']);
        } finally {
            Model::preventLazyLoading(true);
        }
    }

    private function campaignAs(User $person, int $expected, array $headers = []): string
    {
        Queue::fake();
        $template = $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً', 'body' => 'مرحباً']));

        $uuid = $this->actingAs($person)->withHeaders($headers)->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->assertCreated()->json('data.campaign.uuid');
        $this->actingAs($person)->withHeaders($headers)->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => $expected])->assertOk();
        $this->runQueuedCampaign();

        return $uuid;
    }

    private function mailedLeadIds(): array
    {
        return LeadMessage::withoutGlobalScopes()->pluck('lead_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    public function test_a_campaign_approved_by_a_one_company_manager_reaches_only_that_company(): void
    {
        $this->campaignAs($this->manager([$this->alpha]), 1);

        $this->assertSame([$this->alphaLead->id], $this->mailedLeadIds(), 'The queued run must reach exactly the audience the person approved.');
    }

    public function test_a_campaign_approved_by_a_project_limited_manager_reaches_only_that_project(): void
    {
        $this->campaignAs($this->manager([], [$this->betaProject]), 1);

        $this->assertSame([$this->betaLead->id], $this->mailedLeadIds());
    }

    public function test_a_campaign_approved_with_one_company_chosen_in_the_switcher_stays_in_it(): void
    {
        $this->campaignAs($this->t['admin'], 1, ['X-Company-Id' => $this->beta->uuid]);

        $this->assertSame([$this->betaLead->id], $this->mailedLeadIds());
        $this->assertNotContains($this->foreignLead->id, $this->mailedLeadIds(), 'Another workspace is never reached.');
    }

    public function test_a_summary_mail_names_only_the_leads_of_the_persons_own_company(): void
    {
        $person = $this->manager([$this->alpha]);
        $this->asTenant($this->t['tenant'], fn () => $this->alphaLead->forceFill(['assigned_to' => $person->id, 'created_at' => now()])->saveQuietly());
        $this->asTenant($this->t['tenant'], fn () => $this->betaLead->forceFill(['assigned_to' => $person->id, 'created_at' => now()])->saveQuietly());

        DB::table('alert_marks')->where('key', 'like', 'digest:%')->delete();
        Artisan::call('leadflow:send-digests', ['--now' => true, '--kind' => 'daily']);

        $html = DB::table('email_deliveries')->where('tenant_id', $this->t['tenant']->id)->where('to_email', $person->email)->where('kind', 'like', 'digest.%')->pluck('html')->implode(' ');

        $this->assertStringNotContainsString('Beta Buyer', $html, 'A one-company manager must not read the other company’s leads in a summary.');
        $this->assertStringNotContainsString('Stranger Buyer', $html);
    }

    public function test_a_one_company_manager_cannot_make_a_report_link_over_the_whole_workspace(): void
    {
        $manager = $this->manager([$this->alpha]);

        // A public link is read with no person behind it, so it would count the other company's leads too.
        $this->actingAs($manager)->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'client'])->assertStatus(422);
        $this->actingAs($manager)->postJson('/api/v1/report-shares/draft', ['name' => 'x', 'template' => 'client'])->assertStatus(422);

        // Over their own project it works, and it counts that company only.
        $share = $this->actingAs($manager)->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'client', 'project_id' => $this->alphaProject->uuid])->assertCreated()->json('data.share');

        // Nor can it be widened afterwards.
        $this->actingAs($manager)->patchJson("/api/v1/report-shares/{$share['id']}", ['project_id' => null])->assertStatus(422);

        $this->flushHeaders();
        auth()->forgetGuards();
        $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->assertJsonPath('data.kpis.leads', 1);

        // The workspace's own admin still makes a link over everything.
        $all = $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares', ['name' => 'all', 'template' => 'client'])->assertCreated()->json('data.share');
        $this->flushHeaders();
        auth()->forgetGuards();
        $this->getJson('/api/v1/shared/reports/'.basename($all['url']))->assertOk()->assertJsonPath('data.kpis.leads', 2);
    }

    public function test_the_workspace_lead_feed_is_not_offered_to_someone_limited_to_some_companies(): void
    {
        // The null broadcaster runs no channel callback, so a test against it proves nothing: a real driver, throwaway keys.
        config([
            'broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app', 'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 8080, 'broadcasting.connections.reverb.options.scheme' => 'http', 'broadcasting.connections.reverb.options.useTLS' => false,
        ]);
        require base_path('routes/channels.php');

        $channel = 'private-tenant.'.$this->t['tenant']->uuid.'.leads';
        $subscribe = fn (User $as) => $this->actingAs($as, 'sanctum')->postJson('/api/broadcasting/auth', ['socket_id' => '12345.67890', 'channel_name' => $channel]);

        // Which lead arrived, and when, in a company they do not belong to, is more than they may know.
        $subscribe($this->manager([$this->alpha]))->assertForbidden();

        // A manager with no company limit, and the admin, still listen.
        $subscribe($this->manager())->assertOk();
        $subscribe($this->t['admin'])->assertOk();

        // Another workspace's feed is never theirs.
        $this->actingAs($this->other['admin'], 'sanctum')->postJson('/api/broadcasting/auth', ['socket_id' => '12345.67890', 'channel_name' => $channel])->assertForbidden();
    }
}
