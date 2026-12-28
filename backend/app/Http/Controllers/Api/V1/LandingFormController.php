<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Tracking\Forms\FieldPresets;
use App\Domain\Tracking\Forms\FormAftercare;
use App\Domain\Tracking\Forms\FormAnalytics;
use App\Domain\Tracking\Forms\FormAnswerAnalytics;
use App\Domain\Tracking\Forms\FormDefinition;
use App\Domain\Tracking\Forms\FormDesign;
use App\Domain\Tracking\Forms\FormLayout;
use App\Domain\Tracking\Forms\FormPublisher;
use App\Domain\Tracking\Forms\FormSchema;
use App\Domain\Tracking\Forms\FormTemplates;
use App\Domain\Tracking\Forms\LandingJourneyReport;
use App\Domain\Tracking\Forms\LandingPageConfig;
use App\Domain\Tracking\Forms\LandingSlugs;
use App\Domain\Tracking\Forms\PhoneCountries;
use App\Http\Controllers\Controller;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\SheetSource;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Services\AuditLogger;
use App\Services\Leads\PhoneNormalizer;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The landing pages a workspace designs, and the form on each.
 *
 * Reading is for everyone who can see the workspace; making or changing one is a manager's call, because a
 * form is a promise about what is asked of a customer and where each answer goes. A form that could not work —
 * a phone field that lands nowhere, a condition on a field that is not there, a form that cannot reach the
 * person who filled it — is refused with the field it is about, never saved half-made.
 *
 * What a manager edits is a DRAFT. Publishing freezes it as a version; the public page serves the version, so changing the draft never
 * reaches a campaign that is already running.
 */
class LandingFormController extends Controller
{
    public function __construct(private FormSchema $schema, private FormPublisher $publisher, private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', LandingForm::class);

        $f = $request->validate(['status' => ['nullable', Rule::in(LandingForm::STATUSES)], 'project_id' => ['nullable', 'uuid']]);

        $forms = LandingForm::query()->with(['project:id,uuid,name', 'publishedVersion'])->withCount(['links', 'leads' => fn ($q) => $q->visibleTo($request->user())])
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['project_id'] ?? null, fn ($q, $uuid) => $q->whereIn('project_id', Project::where('uuid', $uuid)->select('id')))
            ->latest('id')->limit(200)->get();

        return ApiResponse::success(['forms' => $forms->map(fn (LandingForm $form) => $this->shape($form))->values()]);
    }

    public function presets()
    {
        $this->authorize('viewAny', LandingForm::class);

        return ApiResponse::success([
            'presets' => FieldPresets::all(),
            'types' => FormSchema::TYPES,
            'targets' => ['lead' => FormSchema::LEAD_TARGETS, 'tracking' => FormSchema::TRACKING_TARGETS],
            'countries' => PhoneCountries::DIAL,
            'design' => ['header_layouts' => FormDesign::HEADER_LAYOUTS, 'palette' => FormDesign::PALETTE, 'defaults' => FormDesign::defaults(), 'settings' => FormDesign::settingsDefaults()],
        ]);
    }

    public function templates()
    {
        $this->authorize('viewAny', LandingForm::class);

        return ApiResponse::success(['templates' => collect(FormTemplates::all())->map(fn ($t, $key) => [
            'key' => $key, 'name' => $t['name'], 'description' => $t['description'],
            'fields' => count(array_filter($t['definition']['fields'], fn ($f) => empty($f['hidden']) && ! in_array($f['type'], FormSchema::DISPLAY, true))),
            'steps' => ($t['definition']['settings']['mode'] ?? 'single') === 'multi' ? count($t['definition']['layout']['sections']) : 1,
        ])->values()]);
    }

    public function show(string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->with(['project:id,uuid,name', 'publishedVersion'])->withCount('links')->firstOrFail();
        $this->authorize('view', $form);

        return ApiResponse::success(['form' => $this->shape($form)]);
    }

    /**
     * The completion test: the answers a person would type, run through the page's CURRENT definition exactly as a visitor's
     * would be, and told back what would happen. Nothing is written — no lead, no event, no notification — and the answer says so.
     */
    public function dryRun(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);

        $in = $request->validate(['answers' => ['required', 'array', 'max:60'], 'consent' => ['nullable', 'boolean']]);
        $consent = filter_var($in['consent'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $fields = $this->schema->normalize($form->fields ?? []);
        $result = $this->schema->validateSubmission($fields, $in['answers'], [], $form->layout ?? null, ['default_country' => ($form->settings['default_country'] ?? 'SA')]);
        $errors = $result['errors'] + ($form->consent_required && ! $consent ? ['consent' => 'required'] : []);

        if ($errors !== []) {
            return ApiResponse::success(['ok' => false, 'written' => false, 'errors' => $errors]);
        }

        $lead = $this->schema->toLead($fields, $result['values']);
        $phone = filled($lead['phone'] ?? null) ? app(PhoneNormalizer::class)->normalize((string) $lead['phone']) : null;

        return ApiResponse::success([
            'ok' => true,
            'written' => false,
            'lead' => ['name' => $lead['full_name'] ?? $lead['name'] ?? null, 'phone' => $phone, 'project' => $form->project?->name],
            // The same person written another way is the same lead: say so before a real one arrives.
            'would_rejoin' => $phone !== null && Lead::query()->where('phone_normalized', $phone)->exists(),
            'reaches' => $phone !== null,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', LandingForm::class);

        $template = $request->input('template');
        $base = $template === null ? [] : (FormTemplates::get((string) $template) ?? throw ValidationException::withMessages(['template' => ['unknown']]));

        // A column default never reaches a model that was created without naming the column.
        $data = $this->validated($request, base: $base);
        $form = DB::transaction(function () use ($data, $base, $request) {
            $form = LandingForm::create(array_diff_key($data, ['slug' => true]) + ['status' => 'draft', 'consent_required' => $base['consent_required'] ?? true, 'created_by' => $request->user()->id]);
            $this->holdAddress($form, $data['slug'] ?? null);

            return $form;
        });
        $this->audit->log('landing_form.created', $request->user(), $form, ['after' => ['name' => $form->name, 'status' => $form->status, 'fields' => count($form->fields), 'template' => $template]]);

        return ApiResponse::created(['form' => $this->shape($form->load(['project:id,uuid,name', 'publishedVersion'])->loadCount('links'))]);
    }

    public function update(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);

        $before = ['name' => $form->name, 'status' => $form->status, 'fields' => count($form->fields ?? [])];
        $data = $this->validated($request, $form, partial: true);
        $status = $data['status'] ?? null;
        unset($data['status']);

        // Held to some projects: a page cannot be moved out of them into nobody's.
        abort_if($request->user()->isProjectScoped() && array_key_exists('project_id', $data) && $data['project_id'] === null, 422, 'A page needs a project.');

        $slugBefore = $form->slug;
        $projectBefore = $form->project_id;

        DB::transaction(function () use ($form, $data) {
            $form->update(array_diff_key($data, ['slug' => true]));
            $this->holdAddress($form, $data['slug'] ?? null);
        });

        if ($slugBefore !== null && $form->slug !== $slugBefore) {
            $this->audit->log('landing_form.slug_changed', $request->user(), $form, ['before' => $slugBefore, 'after' => $form->slug]);
        }

        // Every way in moves with the page, or its old links would keep feeding the old project.
        if ($form->project_id !== $projectBefore) {
            TrackingLink::where('landing_form_id', $form->id)->update(['project_id' => $form->project_id]);
        }

        if ($status === 'published') {
            $this->publishOrRefuse($form, $request);
        } elseif ($status !== null) {
            $form->update(['status' => $status]);
        }

        $this->audit->log('landing_form.updated', $request->user(), $form, ['before' => $before, 'after' => ['name' => $form->name, 'status' => $form->status, 'fields' => count($form->fields)]]);

        return ApiResponse::success(['form' => $this->shape($form->refresh()->load(['project:id,uuid,name', 'publishedVersion'])->loadCount('links'))]);
    }

    public function publish(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);

        $this->publishOrRefuse($form, $request);

        return ApiResponse::success(['form' => $this->shape($form->refresh()->load(['project:id,uuid,name', 'publishedVersion'])->loadCount('links'))]);
    }

    public function versions(string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $form);

        $versions = $form->versions()->with('publisher:id,name')->orderByDesc('version')->limit(50)->get();
        $submits = TrackingEvent::query()->whereIn('form_version_id', $versions->pluck('id'))->where('event_type', 'form_submit')
            ->selectRaw('form_version_id, count(*) as n')->groupBy('form_version_id')->pluck('n', 'form_version_id');

        return ApiResponse::success(['versions' => $versions->map(fn ($v) => [
            'id' => $v->uuid, 'version' => $v->version, 'variant' => $v->variant, 'published_at' => $v->published_at->toIso8601String(),
            'published_by' => $v->publisher?->name, 'is_live' => $v->id === $form->published_version_id, 'submissions' => (int) ($submits[$v->id] ?? 0),
        ])->values()]);
    }

    /**
     * Puts an earlier version back as the DRAFT. Nothing the world sees changes until it is published again: restoring is a way to start
     * from what used to work, not a way to switch a running campaign by accident. The live version and every version stay as they were.
     */
    public function restoreVersion(Request $request, string $uuid, string $version)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);

        $old = $form->versions()->where('uuid', $version)->firstOrFail();
        $snapshot = (array) $old->snapshot;

        DB::transaction(function () use ($form, $snapshot) {
            $form->update(array_intersect_key($snapshot, array_flip([
                'headline', 'description', 'benefits', 'cta_label', 'logo_url', 'image_url', 'thank_you_title', 'thank_you_message',
                'consent_required', 'consent_text', 'privacy_url', 'fields', 'layout', 'design', 'settings',
            ])) + ['page' => $snapshot['page'] ?? null]);
        });

        $this->audit->log('landing_form.version_restored', $request->user(), $form, ['after' => ['from_version' => $old->version]]);

        return ApiResponse::success(['form' => $this->shape($form->refresh()->load(['project:id,uuid,name', 'publishedVersion'])->loadCount('links'))]);
    }

    public function analytics(Request $request, string $uuid, FormAnalytics $analytics)
    {
        $form = LandingForm::where('uuid', $uuid)->with('publishedVersion')->firstOrFail();
        $this->authorize('viewAnalytics', $form);

        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);
        $from = now()->subDays($days - 1)->startOfDay();
        $to = now()->endOfDay();

        return ApiResponse::success(['form' => ['id' => $form->uuid, 'name' => $form->name], 'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days]] + $analytics->for($form, $from, $to));
    }

    /** Every form side by side, by platform and campaign. A workspace that may see form analytics at all (the policy of the list). */
    public function compare(Request $request, FormAnswerAnalytics $answers)
    {
        $this->authorize('viewAny', LandingForm::class);

        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);

        return ApiResponse::success(['range' => ['days' => $days]] + $answers->compare(WorkspaceDay::daysAgo($days - 1), WorkspaceDay::end()));
    }

    /** What the answers say: per custom field, how many answered, which answers came with qualified or won leads. Aggregates only. */
    public function answers(Request $request, string $uuid, FormAnswerAnalytics $answers)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('viewAnalytics', $form);

        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);
        $today = WorkspaceDay::today();

        return ApiResponse::success(['form' => ['id' => $form->uuid, 'name' => $form->name], 'range' => ['from' => $today->subDays($days - 1)->toDateString(), 'to' => $today->toDateString(), 'days' => $days]] + $answers->for($form, WorkspaceDay::daysAgo($days - 1), WorkspaceDay::end()));
    }

    /**
     * After they registered: owner, notice and first reach for the people this page brought, one honest state each. Reads only; a
     * recommendation that waits for a person stays waiting, nothing here sends or decides.
     */
    public function aftercare(Request $request, string $uuid, FormAftercare $aftercare)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('viewAnalytics', $form);
        [, , $days] = $this->period($request);
        $today = WorkspaceDay::today();

        return ApiResponse::success($aftercare->for($form, $today->subDays($days - 1)->toDateString(), $today->toDateString()));
    }

    /**
     * How one page performs in sessions: eligible, started, attempted, accepted, rejected, and who they became — by campaign, source, device,
     * version or day, with the sample behind every number and the fields people stopped at (keys and counts, never answers).
     */
    public function journey(Request $request, string $uuid, LandingJourneyReport $report)
    {
        $form = LandingForm::where('uuid', $uuid)->with('publishedVersion')->firstOrFail();
        $this->authorize('viewAnalytics', $form);
        [$from, $to, $days] = $this->period($request);

        return ApiResponse::success(['form' => ['id' => $form->uuid, 'name' => $form->name]] + $report->build(collect([$form]), $from, $to, (string) $request->query('by', 'campaign'), withFields: true) + ['days' => $days]);
    }

    /** The same, across every page this person may see: the page itself becomes a way to group. */
    public function journeyAll(Request $request, LandingJourneyReport $report)
    {
        $this->authorize('viewAny', LandingForm::class);
        abort_unless(Permissions::has($request->user(), 'tracking.view'), 403);
        [$from, $to, $days] = $this->period($request);

        $forms = LandingForm::query()->when($request->query('project'), fn ($q, $uuid) => $q->whereHas('project', fn ($p) => $p->where('uuid', $uuid)))->get();

        return ApiResponse::success($report->build($forms, $from, $to, (string) $request->query('by', 'page')) + ['days' => $days, 'pages' => $forms->count()]);
    }

    /** @return array{0:Carbon,1:Carbon,2:int} */
    private function period(Request $request): array
    {
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);

        return [now()->subDays($days - 1)->startOfDay(), now()->endOfDay(), $days];
    }

    /** A page holds its address from the moment it exists. It cannot give one up: a page always has somewhere it can be reached. */
    /** The people this page brought, as far as this person may see them. */
    public function submissions(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $form);

        $leads = Lead::query()->visibleTo($request->user())->where('landing_form_id', $form->id)->latest('id')->limit(100)->get();

        return ApiResponse::success(['submissions' => $leads->map(fn (Lead $lead) => [
            'id' => $lead->uuid, 'name' => $lead->full_name, 'status' => $lead->status?->value, 'source' => $lead->utm_source ?? $lead->platform, 'campaign' => $lead->utm_campaign, 'created_at' => $lead->created_at?->toIso8601String(),
        ])]);
    }

    private function holdAddress(LandingForm $form, ?string $slug): void
    {
        $slugs = app(LandingSlugs::class);

        if (filled($slug) && $slug !== $form->slug) {
            // Free a moment ago, when it was checked: somebody may have got there since.
            if (! $slugs->claim($form, $slug)) {
                throw $slugs->refuse($slug, 'taken', $form->id);
            }

            $form->forceFill(['slug' => $slug])->save();
        } elseif ($form->page !== null && $form->slug === null) {
            $slugs->assign($form);
        }
    }

    public function duplicate(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('create', LandingForm::class);
        $this->authorize('view', $form);

        // A page's slug and link stay the page's: a copy that is a page takes the next free address, as any new page does.
        $copy = $form->replicate(['uuid', 'status', 'published_version_id', 'published_at', 'created_by', 'slug', 'default_link_id']);
        DB::transaction(function () use ($copy, $form, $request) {
            $copy->fill(['name' => mb_substr($form->name, 0, 140).' (نسخة)', 'status' => 'draft', 'created_by' => $request->user()->id])->save();
            $this->holdAddress($copy, null);
        });

        $this->audit->log('landing_form.duplicated', $request->user(), $copy, ['after' => ['from' => $form->uuid, 'name' => $copy->name]]);

        return ApiResponse::created(['form' => $this->shape($copy->load(['project:id,uuid,name', 'publishedVersion'])->loadCount('links'))]);
    }

    /** A free address for a page, from a name, in any language. */
    public function slug(Request $request, LandingSlugs $slugs)
    {
        $this->authorize('create', LandingForm::class);
        $data = $request->validate(['name' => ['required_without:slug', 'string', 'max:160'], 'slug' => ['nullable', 'string', 'max:64'], 'form' => ['nullable', 'uuid']]);
        $except = isset($data['form']) ? LandingForm::where('uuid', $data['form'])->value('id') : null;

        if (filled($data['slug'] ?? null)) {
            $slug = mb_strtolower(trim($data['slug']));
            $problem = $slugs->problem($slug, $except);

            return ApiResponse::success(['slug' => $slug, 'available' => $problem === null, 'problem' => $problem, 'suggestion' => $problem === null || $problem === 'invalid' ? null : $slugs->suggest($slug, $except)]);
        }

        return ApiResponse::success(['slug' => $slugs->suggest($data['name'], $except), 'available' => true, 'problem' => null, 'suggestion' => null]);
    }

    /**
     * A source of its own for this page: a poster, a booth, an agent. Same page, same form, its own credit — and, for print,
     * its QR, which keeps saying where the visitor came from.
     */
    public function addLink(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);
        abort_unless($form->isPublished() && $form->default_link_id !== null, 422, 'Publish the page first.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'channel' => ['required', Rule::in(array_values(TrackingLink::CHANNELS))],
            'kind' => ['sometimes', Rule::in(['link', 'qr'])],
            'placement' => ['nullable', 'string', 'max:60'],
            'utm_source' => ['nullable', 'string', 'max:255'],
            'utm_medium' => ['nullable', 'string', 'max:255'],
            'utm_campaign' => ['nullable', 'string', 'max:255'],
            'utm_content' => ['nullable', 'string', 'max:255'],
            'utm_term' => ['nullable', 'string', 'max:255'],
        ]);

        $link = TrackingLink::create(array_map(fn ($v) => is_string($v) ? trim(strip_tags($v)) : $v, $data) + [
            'kind' => 'link', 'mode' => 'landing', 'landing_form_id' => $form->id, 'project_id' => $form->project_id, 'is_active' => true, 'created_by' => $request->user()->id,
        ]);
        $this->audit->log('landing_form.link_added', $request->user(), $form, ['after' => ['link' => $link->uuid, 'channel' => $link->channel, 'kind' => $link->kind]]);

        return ApiResponse::created(['link' => ['id' => $link->uuid, 'token' => $link->token, 'name' => $link->name, 'channel' => $link->channel, 'kind' => $link->kind, 'path' => '/t/'.$link->token]]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('delete', $form);

        $this->audit->log('landing_form.deleted', $request->user(), $form, ['before' => ['name' => $form->name]]);
        // Soft-deleted: the leads it brought keep their raw answers and their credit.
        $form->delete();

        return ApiResponse::success(null, 'Form deleted.');
    }

    private function publishOrRefuse(LandingForm $form, Request $request): void
    {
        $problems = $this->publisher->problems($form);

        if ($problems !== []) {
            throw ValidationException::withMessages(collect($problems)->map(fn ($code, $path) => ["{$path}: {$code}"])->all());
        }

        $version = $this->publisher->publish($form, $request->user());
        $this->audit->log('landing_form.published', $request->user(), $form, ['after' => ['version' => $version->version, 'checksum' => $version->checksum]]);
    }

    /**
     * @param  array<string,mixed>  $base  a template's definition, under whatever the request gives
     * @return array<string,mixed>
     */
    private function validated(Request $request, ?LandingForm $current = null, bool $partial = false, array $base = []): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $fieldsRule = $base !== [] ? ['sometimes', 'array', 'min:1', 'max:'.FormSchema::MAX_FIELDS] : [$req, 'array', 'min:1', 'max:'.FormSchema::MAX_FIELDS];

        $data = $request->validate([
            'name' => [$req, 'string', 'max:160'],
            'template' => ['sometimes', 'nullable', 'string', 'max:40'],
            'project_id' => ['nullable', 'uuid'],
            'status' => ['sometimes', Rule::in(LandingForm::STATUSES)],
            'headline' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'benefits' => ['nullable', 'array', 'max:6'],
            'benefits.*' => ['string', 'max:120'],
            'cta_label' => ['nullable', 'string', 'max:60'],
            'logo_url' => ['nullable', 'string', 'max:500'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'privacy_url' => ['nullable', 'string', 'max:500', 'regex:#^https://#i'],
            'thank_you_title' => ['nullable', 'string', 'max:160'],
            'thank_you_message' => ['nullable', 'string', 'max:1000'],
            'consent_required' => ['sometimes', 'boolean'],
            'consent_text' => ['nullable', 'string', 'max:600'],
            'fields' => $fieldsRule,
            'fields.*' => ['array'],
            'layout' => ['sometimes', 'nullable', 'array'],
            'design' => ['sometimes', 'nullable', 'array'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:64'],
            'page' => ['sometimes', 'nullable', 'array'],
        ]);

        unset($data['template']);

        // Plain text only: what a manager types is shown to strangers, so a tag is never kept.
        foreach (['name', 'headline', 'description', 'cta_label', 'thank_you_title', 'thank_you_message', 'consent_text'] as $text) {
            if (isset($data[$text])) {
                $data[$text] = trim(strip_tags($data[$text]));
            }
        }

        if (isset($data['benefits'])) {
            $data['benefits'] = array_values(array_filter(array_map(fn ($b) => trim(strip_tags((string) $b)), $data['benefits']), fn ($b) => $b !== ''));
        }

        // An address is for a page. A form on a tracking link has no business holding a public name.
        if (filled($data['slug'] ?? null) && ($data['page'] ?? $current?->page) === null) {
            throw ValidationException::withMessages(['slug' => ['not_a_page']]);
        }

        if (filled($data['slug'] ?? null)) {
            $data['slug'] = mb_strtolower(trim((string) $data['slug']));

            if (($problem = app(LandingSlugs::class)->problem($data['slug'], $current?->id)) !== null) {
                throw app(LandingSlugs::class)->refuse($data['slug'], $problem, $current?->id);
            }
        }

        if (array_key_exists('page', $data) && $data['page'] !== null) {
            $data['page'] = LandingPageConfig::normalize($data['page']);

            // A sheet this workspace reads leads FROM must not also receive them: every lead would come back in again.
            $mirror = $data['page']['mirror']['spreadsheet_id'] ?? null;

            if ($data['page']['mirror']['enabled'] && $mirror !== null && SheetSource::where('spreadsheet_id', $mirror)->exists()) {
                throw ValidationException::withMessages(['page.mirror.spreadsheet_id' => ['is_a_source']]);
            }
        }

        // Someone held to some projects makes pages for those: a page with no project would be nobody's to see.
        if ($request->user()->isProjectScoped() && $current === null && blank($data['project_id'] ?? null)) {
            throw ValidationException::withMessages(['project_id' => ['required']]);
        }

        // The template under, the request over.
        $merged = $data + array_intersect_key($base, array_flip(['headline', 'description', 'benefits', 'cta_label', 'thank_you_title', 'thank_you_message', 'consent_required', 'consent_text', 'fields', 'layout', 'design', 'settings']));

        foreach (['logo_url', 'image_url'] as $image) {
            if (array_key_exists($image, $merged) && ! FormDesign::imageOk($merged[$image])) {
                throw ValidationException::withMessages([$image => ['invalid_image']]);
            }

            if (filled($merged[$image] ?? null) && str_starts_with((string) $merged[$image], '/api/') && ! Storage::disk('local')->exists('form-assets/'.basename((string) $merged[$image]))) {
                throw ValidationException::withMessages([$image => ['invalid_image']]);
            }
        }

        if (array_key_exists('project_id', $merged)) {
            $merged['project_id'] = blank($merged['project_id']) ? null : Project::where('uuid', $merged['project_id'])->value('id');
            abort_if($merged['project_id'] === null && filled($request->input('project_id')), 404, 'Resource not found.');
        }

        $fieldsGiven = array_key_exists('fields', $merged);
        $layoutGiven = array_key_exists('layout', $merged);

        if ($fieldsGiven) {
            $errors = $this->schema->definitionErrors($merged['fields'], $merged['layout'] ?? $current?->layout);

            if ($errors !== []) {
                throw ValidationException::withMessages(['fields' => collect($errors)->map(fn ($code, $key) => "{$key}: {$code}")->values()->all()]);
            }

            $merged['fields'] = $this->schema->normalize($merged['fields']);
        }

        if ($fieldsGiven || $layoutGiven) {
            $fields = $merged['fields'] ?? $this->schema->normalize($current?->fields ?? []);
            $merged['layout'] = (new FormLayout)->normalize($layoutGiven ? $merged['layout'] : $current?->layout, $fields);
        }

        if (array_key_exists('design', $merged) || array_key_exists('settings', $merged)) {
            $keys = array_column($merged['fields'] ?? $this->schema->normalize($current?->fields ?? []), 'key');
            $problems = FormDesign::errors((array) ($merged['design'] ?? $current?->design ?? []), (array) ($merged['settings'] ?? $current?->settings ?? []), $keys);

            if ($problems !== []) {
                throw ValidationException::withMessages(collect($problems)->map(fn ($code, $path) => [$code])->all());
            }

            if (array_key_exists('design', $merged)) {
                $merged['design'] = FormDesign::normalizeDesign((array) $merged['design']);
            }

            if (array_key_exists('settings', $merged)) {
                $merged['settings'] = FormDesign::normalizeSettings((array) $merged['settings'], max(1, (int) collect($merged['fields'] ?? $current?->fields ?? [])->max('step')));
            }
        }

        return $merged;
    }

    /** Which spreadsheet a page copies to is for those who can change it. @return array<string,mixed> */
    private function pageFor(LandingForm $form): array
    {
        $page = LandingPageConfig::normalize($form->page);
        $user = request()->user();

        if ($user !== null && ! Permissions::has($user, 'tracking.edit')) {
            unset($page['mirror']);
        }

        return $page;
    }

    /** @return array<string,mixed> */
    private function shape(LandingForm $form): array
    {
        $snapshot = FormDefinition::snapshot($form);
        $live = $form->published_version_id ? $form->publishedVersion : null;

        return [
            'id' => $form->uuid,
            'name' => $form->name,
            'status' => $form->status,
            'project' => $form->project ? ['id' => $form->project->uuid, 'name' => $form->project->name] : null,
            'headline' => $form->headline,
            'description' => $form->description,
            'benefits' => $form->benefits ?? [],
            'cta_label' => $form->cta_label,
            'logo_url' => $form->logo_url,
            'image_url' => $form->image_url,
            'thank_you_title' => $form->thank_you_title,
            'thank_you_message' => $form->thank_you_message,
            'consent_required' => (bool) $form->consent_required,
            'consent_text' => $form->consent_text,
            'privacy_url' => $form->privacy_url,
            'fields' => $snapshot['fields'],
            'layout' => $snapshot['layout'],
            'design' => $snapshot['design'],
            'settings' => $snapshot['settings'],
            'slug' => $form->slug,
            'page' => $form->page === null ? null : $this->pageFor($form),
            'public_path' => $form->slug ? '/p/'.$form->slug : null,
            'steps' => FormDefinition::steps($snapshot),
            'published_version' => $live ? ['id' => $live->uuid, 'version' => $live->version, 'published_at' => $live->published_at->toIso8601String()] : null,
            'has_unpublished_changes' => $live !== null && $live->checksum !== FormDefinition::checksum($snapshot),
            'links_count' => $form->links_count ?? null,
            'leads_count' => $form->leads_count ?? null,
            'created_at' => $form->created_at?->toIso8601String(),
            'updated_at' => $form->updated_at?->toIso8601String(),
        ];
    }
}
