<?php

namespace Tests\Feature;

use App\Domain\Exports\ActingScope;
use App\Domain\Exports\ExportBuilder;
use App\Domain\Messaging\CampaignAudience;
use App\Enums\Role;
use App\Jobs\RunDataExport;
use App\Jobs\RunMessageCampaign;
use App\Models\Company;
use App\Models\DataExport;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageTemplate;
use App\Models\PermissionRule;
use App\Models\Project;
use App\Services\Email\EmailSender;
use App\Support\CompanyContext;
use App\Support\ProjectContext;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Work that runs outside a request (a queued job, a scheduled command) has no company or project context of its own,
 * so a global scope that depends on the request is inert there. Whatever such work does on a person's behalf must
 * re-enter that person's limits (ActingScope), or a limited person's click reaches what they could not see.
 */
class OutOfRequestScopeTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Company $alpha;

    private Company $beta;

    protected function setUp(): void
    {
        parent::setUp();
        // A worker is not a request: the test reads the lead's workspace lazily the way production does.
        Model::preventLazyLoading(false);
        $this->fakeMailer();
        $this->t = $this->provisionTenant('Holding');

        $this->asTenant($this->t['tenant'], function () {
            $this->alpha = Company::create(['name' => 'Alpha', 'is_active' => true]);
            $this->beta = Company::create(['name' => 'Beta', 'is_active' => true]);
        });
    }

    private function leadIn(Company $company, string $name, string $email): Lead
    {
        return $this->asTenant($this->t['tenant'], function () use ($company, $name, $email) {
            $project = Project::create(['name' => $name.' project', 'company_id' => $company->id]);

            return Lead::create(['full_name' => $name, 'email' => $email, 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'new', 'project_id' => $project->id]);
        });
    }

    /** The queue worker has no request: nothing of the last request's limits is left standing. */
    private function leaveTheRequest(): void
    {
        auth()->forgetGuards();
        app(CompanyContext::class)->restrictTo(null);
        app(CompanyContext::class)->select(null);
        app(ProjectContext::class)->clear();
    }

    public function test_a_campaign_a_one_company_manager_approved_reaches_only_that_company_when_the_worker_runs_it(): void
    {
        $manager = $this->makeUser($this->t['tenant'], Role::Manager);
        $manager->companies()->attach($this->alpha->id);
        $manager = $manager->fresh();

        $mine = $this->leadIn($this->alpha, 'Alpha Lead', 'alpha@example.test');
        $theirs = $this->leadIn($this->beta, 'Beta Lead', 'beta@example.test');
        $template = $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً {{name}}', 'body' => 'مرحباً {{name}}']));

        Queue::fake();
        $uuid = $this->actingAs($manager)->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->assertCreated()->json('data.campaign.uuid');
        // What the manager sees is one lead, and that is the size they approve.
        $this->actingAs($manager)->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1])->assertOk();
        Queue::assertPushed(RunMessageCampaign::class);

        $campaign = MessageCampaign::withoutGlobalScopes()->where('uuid', $uuid)->firstOrFail();
        $this->leaveTheRequest();

        (new RunMessageCampaign($campaign->id, $this->t['tenant']->id))->handle(app(TenantContext::class), app(CampaignAudience::class), app(EmailSender::class));

        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $mine->id)->count(), 'The company the manager works in is mailed.');
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('lead_id', $theirs->id)->count(), 'The other company must not be mailed by a manager who cannot see it.');
        $this->assertSame(1, MessageCampaign::withoutGlobalScopes()->whereKey($campaign->id)->value('queued_count'));
    }

    public function test_a_campaign_whose_approver_is_gone_sends_nothing(): void
    {
        $this->leadIn($this->alpha, 'Alpha Lead', 'alpha@example.test');
        $template = $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 's', 'body' => 'b']));
        $campaign = $this->asTenant($this->t['tenant'], fn () => MessageCampaign::create(['name' => 'x', 'message_template_id' => $template->id, 'filters' => [], 'status' => 'approved', 'audience_count' => 1, 'approved_by' => null]));

        (new RunMessageCampaign($campaign->id, $this->t['tenant']->id))->handle(app(TenantContext::class), app(CampaignAudience::class), app(EmailSender::class));

        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count(), 'Nobody to answer for the limits: nothing goes out.');
        $this->assertSame('failed', MessageCampaign::withoutGlobalScopes()->whereKey($campaign->id)->value('status'));
    }

    public function test_acting_scope_applies_a_persons_company_and_project_limits_with_no_session(): void
    {
        $this->leadIn($this->alpha, 'Alpha Lead', 'a@example.test');
        $this->leadIn($this->beta, 'Beta Lead', 'b@example.test');

        $oneCompany = $this->makeUser($this->t['tenant'], Role::Manager);
        $oneCompany->companies()->attach($this->alpha->id);
        $oneCompany = $oneCompany->fresh();

        $scoped = $this->makeUser($this->t['tenant'], Role::ProjectManager);
        $scope = app(ActingScope::class);

        $this->leaveTheRequest();
        $count = fn () => Lead::query()->count();

        $this->assertSame(2, $this->asTenant($this->t['tenant'], $count), 'With no person behind it a worker sees the workspace.');
        $this->assertSame(1, $this->asTenant($this->t['tenant'], fn () => $scope->run($oneCompany, null, $count)), 'A one-company manager keeps that company.');
        $this->assertSame(0, $this->asTenant($this->t['tenant'], fn () => $scope->run($scoped, null, $count)), 'A project-limited role with no project given sees nothing.');
        $this->assertSame(2, $this->asTenant($this->t['tenant'], fn () => $scope->run($this->t['admin'], null, $count)), 'An admin keeps the whole workspace.');
        // Nothing of one run is left standing for the next work on the worker.
        $this->assertSame(2, $this->asTenant($this->t['tenant'], $count));
    }

    public function test_a_background_export_run_by_a_worker_keeps_the_askers_company_limits(): void
    {
        Storage::fake('local');
        $this->leadIn($this->alpha, 'Alpha Lead', 'a@example.test');
        $this->leadIn($this->beta, 'Beta Lead', 'b@example.test');

        $manager = $this->makeUser($this->t['tenant'], Role::SalesManager);
        $manager->companies()->attach($this->alpha->id);
        $manager = $manager->fresh();
        $this->asTenant($this->t['tenant'], fn () => PermissionRule::create(['layer' => 'user', 'user_id' => $manager->id, 'permission' => 'leads.export', 'effect' => 'allow']));

        Queue::fake();
        $id = $this->actingAs($manager)->postJson('/api/v1/exports', ['kind' => 'leads', 'format' => 'csv'])->assertCreated()->json('data.export.id');
        $export = DataExport::withoutGlobalScopes()->where('uuid', $id)->firstOrFail();
        $this->leaveTheRequest();

        (new RunDataExport($export->id, $this->t['tenant']->id))->handle(app(ExportBuilder::class), app(TenantContext::class));

        $file = Storage::disk('local')->get(DataExport::withoutGlobalScopes()->whereKey($export->id)->value('path'));
        $this->assertStringContainsString('Alpha Lead', $file);
        $this->assertStringNotContainsString('Beta Lead', $file, 'The worker must not widen what the person could see.');
    }
}
