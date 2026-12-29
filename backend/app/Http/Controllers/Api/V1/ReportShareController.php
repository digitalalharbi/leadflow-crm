<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Analytics\LeadBreakdown;
use App\Domain\Mail\EmailDeliveries;
use App\Domain\Mail\OutboundEmail;
use App\Domain\Mail\ReportEmail;
use App\Domain\Reports\LiveReport;
use App\Domain\Reports\ReportExport;
use App\Domain\Reports\ReportPresets;
use App\Domain\Reports\ReportTemplates;
use App\Enums\Platform;
use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Models\Project;
use App\Models\ReportShare;
use App\Models\ReportShareView;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\CompanyContext;
use App\Support\ProjectContext;
use App\Support\TenantContext;
use App\Support\WorkspaceDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The links a workspace hands out to its live reports, and what each is allowed to show.
 *
 * Making, changing, revoking and regenerating a link are all audited: a link is a way into the
 * numbers, and "who opened that door, and when was it shut" has to have an answer.
 */
class ReportShareController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', ReportShare::class);

        return ApiResponse::success([
            'shares' => $this->shares()->with(['project:id,uuid,name', 'partner:id,uuid,name,show_revenue', 'schedules'])->latest('id')->get()->map(fn (ReportShare $s) => $this->present($s)),
            // The reports a workspace starts from, ready-made: who each is for, how far back it looks, what it carries.
            'presets' => ReportPresets::all(),
            'templates' => collect(ReportTemplates::TEMPLATES)->map(fn ($_, $key) => ['key' => $key, 'sections' => ReportTemplates::sectionsFor($key), 'layout' => ReportTemplates::layoutFor($key)])->values(),
            'sections' => ReportTemplates::SECTIONS,
            // The registry: what each section is and which of its figures can be chosen — the settings screen draws itself from this.
            'components' => array_values(ReportTemplates::components()),
            'money' => ReportTemplates::MONEY,
            // The sections this person may not put in a report: they cannot see what they are built from.
            'unavailable' => array_values(array_filter(ReportTemplates::SECTIONS, fn (string $s) => ! Permissions::sees($request->user(), "report.section.{$s}"))),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', ReportShare::class);

        $data = $this->validated($request);
        // Someone limited to some projects shares those; a report over the whole company is more than they can see.
        $this->assertLinkStaysInsideTheirLimits($data);
        // A preset fills in what the form leaves out; anything the form says wins.
        $preset = isset($data['preset']) ? ReportPresets::find($data['preset']) : null;
        $template = $data['template'] ?? $preset['template'];
        abort_if(($preset['needs_partner'] ?? false) && empty($data['partner_id']), 422, 'A partner report needs a partner.');
        [$layout, $sections] = $this->shape($data, $template, null);
        $this->assertMaySee($request, $sections);

        $share = new ReportShare([
            'name' => $data['name'],
            'template' => $template,
            'sections' => $sections,
            'layout' => $layout,
            'compare' => (bool) ($data['compare'] ?? $preset['compare'] ?? false),
            'refresh_seconds' => $data['refresh_seconds'] ?? $preset['refresh_seconds'] ?? 60,
            'days' => $data['days'] ?? $preset['days'] ?? 30,
            'filters' => $this->filters($data),
            'default_view' => $data['default_view'] ?? null,
            'allow_download' => (bool) ($data['allow_download'] ?? false),
            'project_id' => $this->projectId($data),
            'partner_id' => $this->partnerId($data),
            'expires_at' => $data['expires_at'] ?? null,
            'created_by' => $request->user()->id,
        ]);
        $share->setPassword($data['password'] ?? null);
        $share->rotateToken();
        $share->save();

        $this->audit->log('report_share.created', $request->user(), $share, ['after' => $this->trail($share)]);

        return ApiResponse::created(['share' => $this->present($share->load('project', 'partner'))]);
    }

    public function update(Request $request, string $uuid)
    {
        $share = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $share);

        // A snapshot can be renamed and have its download switched, and that is all: what it shows is what it showed.
        abort_if($share->isSnapshot() && array_diff(array_keys($request->all()), ['name', 'allow_download']) !== [], 422, 'A snapshot cannot be changed.');

        $data = $this->validated($request, partial: true);
        $before = $this->trail($share);

        $share->fill(array_filter([
            'name' => $data['name'] ?? null,
            'template' => $data['template'] ?? null,
            'days' => $data['days'] ?? null,
        ], fn ($v) => $v !== null));

        if (isset($data['layout']) || isset($data['sections'])) {
            [$layout, $sections] = $this->shape($data, $share->template, $share);
            $this->assertMaySee($request, $sections, array_filter($share->sections ?? []));
            $share->layout = $layout;
            $share->sections = $sections;
        }

        if (array_key_exists('filters', $data)) {
            $share->filters = $this->filters($data);
        }

        foreach (['compare', 'refresh_seconds', 'default_view', 'allow_download'] as $field) {
            if (array_key_exists($field, $data)) {
                $share->{$field} = $data[$field];
            }
        }

        if (array_key_exists('project_id', $data)) {
            $this->assertLinkStaysInsideTheirLimits($data);
            $share->project_id = $this->projectId($data);
        }

        if (array_key_exists('partner_id', $data)) {
            $share->partner_id = $this->partnerId($data);
        }

        if (array_key_exists('expires_at', $data)) {
            $share->expires_at = $data['expires_at'];
        }

        // A password is set by giving one and removed by sending null; leaving it out changes nothing.
        if (array_key_exists('password', $data)) {
            $share->setPassword($data['password']);
        }

        $share->save();
        $this->audit->log('report_share.updated', $request->user(), $share, ['before' => $before, 'after' => $this->trail($share)]);

        return ApiResponse::success(['share' => $this->present($share->load('project', 'partner'))]);
    }

    /** Shut the door: the link answers "gone" from now on, and the record stays. */
    public function revoke(Request $request, string $uuid)
    {
        $share = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $share);

        $was = $share->status();
        $share->forceFill(['revoked_at' => now()])->save();
        $this->audit->log('report_share.revoked', $request->user(), $share, ['before' => ['name' => $share->name, 'status' => $was], 'after' => ['name' => $share->name, 'status' => $share->status()]]);

        return ApiResponse::success(['share' => $this->present($share->load('project', 'partner'))]);
    }

    public function pause(Request $request, string $uuid)
    {
        return $this->mark($request, $uuid, 'report_share.paused', ['paused_at' => now()]);
    }

    /** Back on the same address: the people who have the link did not have to be told anything. */
    public function resume(Request $request, string $uuid)
    {
        return $this->mark($request, $uuid, 'report_share.resumed', ['paused_at' => null, 'archived_at' => null]);
    }

    public function archive(Request $request, string $uuid)
    {
        return $this->mark($request, $uuid, 'report_share.archived', ['archived_at' => now()]);
    }

    private function mark(Request $request, string $uuid, string $action, array $change)
    {
        $share = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $share);

        $was = $share->status();
        $share->forceFill($change)->save();
        $this->audit->log($action, $request->user(), $share, ['before' => ['name' => $share->name, 'status' => $was], 'after' => ['name' => $share->name, 'status' => $share->status()]]);

        return ApiResponse::success(['share' => $this->present($share->load('project', 'partner'))]);
    }

    /** The same report on its own new link; the original and its schedules are untouched. */
    public function duplicate(Request $request, string $uuid)
    {
        $source = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $source);
        $this->authorize('create', ReportShare::class);

        $copy = $this->copyOf($request, $source, $source->name.' — نسخة');
        $copy->save();
        $this->audit->log('report_share.duplicated', $request->user(), $copy, ['after' => $this->trail($copy), 'from' => $source->uuid]);

        return ApiResponse::created(['share' => $this->present($copy->load('project', 'partner'))]);
    }

    /**
     * A frozen copy: the report as it stands now, on its own link, with what it covered and how it was made. Later sales do
     * not change it, and neither does editing the live report it came from.
     */
    public function snapshot(Request $request, string $uuid, LiveReport $report)
    {
        $source = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $source);
        abort_if($source->isSnapshot(), 422, 'This report is already a snapshot.');

        $tenant = app(TenantContext::class)->get();
        $payload = $report->build($source->setRelation('tenant', $tenant));
        $at = now();

        $snapshot = $this->copyOf($request, $source, $source->name.' — '.$at->toDateString());
        $snapshot->forceFill([
            'frozen_payload' => $payload,
            'frozen_meta' => [
                'generated_at' => $at->toIso8601String(),
                'days' => (int) $source->days,
                'project' => $source->project?->name,
                'currency' => $tenant?->settings?->currency,
                'timezone' => $tenant?->settings?->timezone,
                'generated_by' => $request->user()->name,
                'definitions' => 1,
            ],
        ])->save();

        $this->audit->log('report_share.snapshot', $request->user(), $snapshot, ['after' => $this->trail($snapshot), 'from' => $source->uuid]);

        return ApiResponse::created(['share' => $this->present($snapshot->load('project', 'partner'))]);
    }

    private function copyOf(Request $request, ReportShare $source, string $name): ReportShare
    {
        $copy = new ReportShare($source->only(['template', 'sections', 'layout', 'compare', 'refresh_seconds', 'days', 'project_id', 'partner_id', 'filters', 'default_view', 'allow_download']) + [
            'name' => mb_substr($name, 0, 190), 'created_by' => $request->user()->id,
        ]);
        $copy->rotateToken();

        return $copy;
    }

    /** A new link in place of the old: whoever has the old one is locked out, and a revoked report is open again. */
    public function regenerate(Request $request, string $uuid)
    {
        $share = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $share);

        $was = $share->status();
        $share->rotateToken();
        $share->revoked_at = null;
        $share->save();
        $this->audit->log('report_share.regenerated', $request->user(), $share, ['before' => ['name' => $share->name, 'status' => $was, 'address' => 'previous'], 'after' => ['name' => $share->name, 'status' => $share->status(), 'address' => 'renewed']]);

        return ApiResponse::success(['share' => $this->present($share->load('project', 'partner'))]);
    }

    /**
     * Sends the link to a report by email — one queued delivery per recipient, the same message never
     * twice to the same person in the same hour. The email carries the link, not the numbers.
     */
    public function email(Request $request, string $uuid, EmailDeliveries $deliveries)
    {
        $share = $this->shares()->where('uuid', $uuid)->with(['tenant.branding', 'tenant.settings'])->firstOrFail();
        $this->authorize('update', $share);
        abort_if($share->status() !== 'active', 422, 'Only an active link can be sent.');

        $data = $request->validate([
            'recipients' => ['required', 'array', 'min:1', 'max:20'],
            'recipients.*' => ['required', 'email:rfc', 'max:190'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $queued = [];

        foreach (array_values(array_unique(array_map('strtolower', $data['recipients']))) as $address) {
            $mail = ReportEmail::compose($share, $address, $data['message'] ?? null, $request->user());
            $queued[] = $deliveries->queue(
                new OutboundEmail($address, null, $mail['subject'], $mail['html'], null, '', '', hash('sha256', "{$share->id}|{$address}|".now()->format('Y-m-d H')), ['kind' => 'report']),
                ['kind' => 'report', 'subject_type' => 'report_share', 'subject_id' => $share->id],
                $request->user(),
            );
        }

        $this->audit->log('report_share.emailed', $request->user(), $share, ['recipients' => count($queued)]);

        return ApiResponse::created(['deliveries' => collect($queued)->map(fn ($d) => ['id' => $d->uuid, 'to' => $d->to_email, 'status' => $d->status, 'provider' => $d->provider])->all()]);
    }

    /**
     * The report as the team sees it: every section that is on, including the ones kept for the team —
     * less whatever this viewer may not see (a person without spend may not read the cost section
     * through a preview any more than through the page it is built from). What was withheld is named.
     */
    public function preview(Request $request, string $uuid)
    {
        $share = $this->shares()->where('uuid', $uuid)->with('partner')->firstOrFail();
        $this->authorize('view', $share);

        $sees = fn (string $section) => Permissions::sees($request->user(), "report.section.{$section}");
        $withheld = array_values(array_filter(array_keys(array_filter($share->sections ?? [])), fn (string $s) => ! $sees($s)));

        return ApiResponse::success(app(LiveReport::class)->build($share->setRelation('tenant', $request->user()->tenant), 'team', $sees) + ['withheld' => $withheld]);
    }

    /**
     * The report as a spreadsheet: CSV or XLSX of exactly what the preview shows this viewer (a snapshot exports its
     * frozen figures). Built from the already-gated payload, so a person without the cost section gets no cost rows.
     */
    public function export(Request $request, string $uuid)
    {
        $share = $this->shares()->where('uuid', $uuid)->with('partner')->firstOrFail();
        $this->authorize('view', $share);
        $format = $request->validate(['format' => ['sometimes', Rule::in(['csv', 'xlsx'])]])['format'] ?? 'csv';

        $sees = fn (string $section) => Permissions::sees($request->user(), "report.section.{$section}");
        $payload = $share->isSnapshot() && is_array($share->frozen_payload)
            ? $share->frozen_payload
            : app(LiveReport::class)->build($share->setRelation('tenant', $request->user()->tenant), 'team', $sees);

        $locale = (string) ($request->user()->locale ?? 'ar');
        $name = (Str::slug($share->name) ?: 'report').'-'.now()->toDateString().'.'.$format;
        $this->audit->log('report_share.exported', $request->user(), $share, ['format' => $format]);

        if ($format === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'rep');
            ReportExport::xlsx($payload, $locale, $path, mb_substr($share->name, 0, 31));

            return response()->download($path, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
        }

        return response()->streamDownload(function () use ($payload, $locale) {
            $out = fopen('php://output', 'w');
            ReportExport::csv($payload, $locale, $out);
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The report as it would be if this form were saved, before anything is: the team's view of a layout that exists only
     * in the settings screen. Nothing is stored and no link is made. What the viewer may not see is not built, exactly as
     * in {@see self::preview()}, so a preview cannot show a person more than saving would let them hand out.
     */
    public function draft(Request $request)
    {
        $this->authorize('create', ReportShare::class);

        $data = $this->validated($request);
        $this->assertLinkStaysInsideTheirLimits($data);
        $template = $data['template'] ?? ReportPresets::find($data['preset'])['template'];
        [$layout, $sections] = $this->shape($data, $template, null);

        $share = new ReportShare([
            'name' => $data['name'], 'template' => $template, 'sections' => $sections, 'layout' => $layout,
            'compare' => (bool) ($data['compare'] ?? false), 'days' => $data['days'] ?? 30, 'filters' => $this->filters($data), 'default_view' => $data['default_view'] ?? null,
            'project_id' => $this->projectId($data), 'partner_id' => $this->partnerId($data), 'refresh_seconds' => $data['refresh_seconds'] ?? 60,
        ]);

        $sees = fn (string $section) => Permissions::sees($request->user(), "report.section.{$section}");
        $withheld = array_values(array_filter(array_keys(array_filter($sections)), fn (string $s) => ! $sees($s)));

        return ApiResponse::success(app(LiveReport::class)->build($share->setRelation('tenant', $request->user()->tenant), 'team', $sees) + ['withheld' => $withheld]);
    }

    /** Who opened a link and when: the views over time, how many different visitors, and the last few. */
    public function analytics(Request $request, string $uuid)
    {
        $share = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $share);

        $views = ReportShareView::query()->where('report_share_id', $share->id);
        $since = WorkspaceDay::daysAgo(29);
        $daily = (clone $views)->where('viewed_at', '>=', $since)->selectRaw(WorkspaceDay::sqlDay('viewed_at').' as day, count(*) as n')->groupBy('day')->pluck('n', 'day');

        return ApiResponse::success([
            'total' => (int) $share->view_count,
            'unique' => (int) (clone $views)->distinct()->count('viewer_hash'),
            'last_viewed_at' => $share->last_viewed_at?->toIso8601String(),
            'daily' => collect(range(0, 29))->map(fn (int $i) => WorkspaceDay::date($since->copy()->addDays($i)))->map(fn (string $d) => ['date' => $d, 'views' => (int) ($daily[$d] ?? 0)])->all(),
            'recent' => (clone $views)->latest('viewed_at')->limit(8)->get(['viewed_at', 'device'])->map(fn ($v) => ['at' => $v->viewed_at->toIso8601String(), 'device' => $v->device])->all(),
        ]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $share = $this->shares()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('delete', $share);

        $this->audit->log('report_share.deleted', $request->user(), $share, ['before' => $this->trail($share)]);
        $share->delete();

        return ApiResponse::success(['deleted' => true]);
    }

    /** @return array<string,mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'preset' => ['sometimes', Rule::in(array_keys(ReportPresets::PRESETS))],
            'template' => [$partial ? 'sometimes' : 'required_without:preset', Rule::in(array_keys(ReportTemplates::TEMPLATES))],
            'sections' => ['sometimes', 'array'],
            'sections.*' => ['boolean'],
            'layout' => ['sometimes', 'array', 'max:40'],
            'layout.*.key' => ['required', 'string', 'max:32'],
            'layout.*.on' => ['required', 'boolean'],
            'layout.*.visible_to' => ['sometimes', Rule::in(ReportTemplates::VISIBILITY)],
            'layout.*.days' => ['sometimes', 'nullable', Rule::in(ReportTemplates::PERIODS)],
            'layout.*.options' => ['sometimes', 'nullable', 'array:metrics,platforms'],
            'layout.*.options.metrics' => ['sometimes', 'nullable', 'array', 'max:20'],
            'layout.*.options.metrics.*' => ['string', 'max:32'],
            'layout.*.options.platforms' => ['sometimes', 'nullable', 'array', 'max:12'],
            'layout.*.options.platforms.*' => ['string', 'max:32'],
            'compare' => ['sometimes', 'boolean'],
            'refresh_seconds' => ['sometimes', 'integer', Rule::in([30, 60, 300, 900])],
            'default_view' => ['sometimes', 'nullable', Rule::in(['page', 'slides'])],
            'allow_download' => ['sometimes', 'boolean'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'project_id' => ['sometimes', 'nullable', 'uuid'],
            'partner_id' => ['sometimes', 'nullable', 'uuid'],
            'password' => ['sometimes', 'nullable', 'string', 'min:4', 'max:100'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'filters' => ['sometimes', 'nullable', 'array:from,to,platforms,dimension'],
            'filters.from' => ['nullable', 'date_format:Y-m-d', 'required_with:filters.to'],
            'filters.to' => ['nullable', 'date_format:Y-m-d', 'required_with:filters.from', 'after_or_equal:filters.from'],
            // The breakdown section's dimension: a column or one of the workspace's own fields; an unknown one shows nothing.
            'filters.dimension' => ['nullable', 'string', 'regex:/^('.implode('|', LeadBreakdown::linkDimensions()).'|cf:[A-Za-z0-9_\-]{1,60})$/'],
            'filters.platforms' => ['nullable', 'array', 'max:12'],
            'filters.platforms.*' => [Rule::enum(Platform::class)],
        ]);
    }

    /** @return array<string,mixed>|null only what was really chosen */
    private function filters(array $data): ?array
    {
        $given = array_filter((array) ($data['filters'] ?? []));

        if (isset($given['from'], $given['to'])) {
            abort_if(Carbon::parse($given['from'])->diffInDays(Carbon::parse($given['to'])) > 365, 422, 'A report covers at most a year.');
        }

        return $given ?: null;
    }

    /**
     * The layout and the on/off map of a report, from whichever the caller sent: a layout is kept as
     * given (cleaned), a plain map applies its switches to the template's order — or to the layout
     * the report already has.
     *
     * @return array{0:list<array<string,mixed>>,1:array<string,bool>}
     */
    private function shape(array $data, string $template, ?ReportShare $current): array
    {
        if (isset($data['layout'])) {
            // A figure that is not one of the component's own is refused, not silently dropped: a link must show what its maker chose.
            foreach ($data['layout'] as $i => $row) {
                $known = ReportTemplates::COMPONENTS[$row['key'] ?? '']['metrics'] ?? null;
                $unknown = $known === null ? [] : array_values(array_diff((array) ($row['options']['metrics'] ?? []), $known));

                if ($unknown !== []) {
                    throw ValidationException::withMessages(["layout.{$i}.options.metrics" => ['Not a figure of this component: '.implode(', ', $unknown)]]);
                }
            }

            $layout = ReportTemplates::normaliseLayout($data['layout'], $template);
        } elseif (isset($data['sections'])) {
            $base = $current ? ReportTemplates::layoutOf($current) : ReportTemplates::layoutFor($template);
            $layout = array_map(fn (array $row) => ['on' => (bool) ($data['sections'][$row['key']] ?? false)] + $row, $base);
        } else {
            $layout = ReportTemplates::layoutFor($template);
        }

        return [$layout, collect($layout)->mapWithKeys(fn (array $row) => [$row['key'] => $row['on']])->all()];
    }

    /**
     * Nobody puts a section in a report that is built from what they may not see: a person who
     * cannot see spend cannot hand out a cost section. Sections already on are left alone.
     *
     * @param  array<string,bool>  $sections
     * @param  array<string,bool>  $already
     */
    private function assertMaySee(Request $request, array $sections, array $already = []): void
    {
        foreach (array_keys(array_filter($sections)) as $section) {
            if (! isset($already[$section]) && ! Permissions::sees($request->user(), "report.section.{$section}")) {
                throw ValidationException::withMessages(['sections' => ["You cannot add the {$section} section."]]);
            }
        }
    }

    /**
     * A public link is read with no person behind it, so it holds no company or project limit of its own: it counts what
     * its project is, or the whole workspace when it has none. Someone limited to some projects, or to some companies,
     * may therefore only make one over a project they can see — a link over everything would show what they cannot.
     */
    private function assertLinkStaysInsideTheirLimits(array $data): void
    {
        $limited = app(ProjectContext::class)->ids() !== null || app(CompanyContext::class)->allowed() !== null;

        abort_if($limited && empty($data['project_id']), 422, 'Choose one of your projects for this report.');
    }

    /** The links this person may see. Someone limited to some projects sees those projects' links, and no company-wide one. */
    private function shares(): Builder
    {
        $ids = app(ProjectContext::class)->ids();

        return ReportShare::query()->when($ids !== null, fn ($q) => $q->whereIn('project_id', $ids ?: [-1]));
    }

    private function partnerId(array $data): ?int
    {
        return empty($data['partner_id']) ? null : Partner::where('uuid', $data['partner_id'])->firstOrFail()->id;
    }

    private function projectId(array $data): ?int
    {
        if (empty($data['project_id'])) {
            return null;
        }

        return Project::where('uuid', $data['project_id'])->firstOrFail()->id;
    }

    /** What the audit trail remembers: never the token, never the password. */
    private function trail(ReportShare $share): array
    {
        return [
            'name' => $share->name, 'template' => $share->template, 'sections' => $share->sections, 'days' => $share->days,
            'filters' => $share->filters, 'allow_download' => (bool) $share->allow_download,
            'project_id' => $share->project_id, 'partner_id' => $share->partner_id, 'expires_at' => $share->expires_at?->toIso8601String(), 'has_password' => $share->hasPassword(),
        ];
    }

    /** @return array<string,mixed> */
    private function present(ReportShare $share): array
    {
        return [
            'id' => $share->uuid,
            'name' => $share->name,
            'template' => $share->template,
            // What it really shows: for a partner's report, less than was switched on.
            'sections' => ReportTemplates::effective($share->sections, $share->partner_id ? $share->partner : null),
            'layout' => ReportTemplates::layoutOf($share),
            'compare' => (bool) $share->compare,
            'refresh_seconds' => (int) ($share->refresh_seconds ?: 60),
            'partner' => $share->partner_id ? ['id' => $share->partner?->uuid, 'name' => $share->partner?->name, 'show_revenue' => (bool) $share->partner?->show_revenue] : null,
            'days' => $share->days,
            'filters' => $share->filters,
            'default_view' => $share->default_view ?? 'page',
            'allow_download' => (bool) $share->allow_download,
            'project' => $share->relationLoaded('project') && $share->project ? ['id' => $share->project->uuid, 'name' => $share->project->name] : null,
            'url' => $share->url(),
            'status' => $share->status(),
            'kind' => $share->isSnapshot() ? 'snapshot' : 'live',
            'snapshot' => $share->frozen_meta,
            'has_password' => $share->hasPassword(),
            'expires_at' => $share->expires_at?->toIso8601String(),
            'revoked_at' => $share->revoked_at?->toIso8601String(),
            'view_count' => $share->view_count,
            'last_viewed_at' => $share->last_viewed_at?->toIso8601String(),
            'created_at' => $share->created_at?->toIso8601String(),
            // How it sends itself, at a glance; the schedules themselves are managed on their own endpoint.
            'schedules' => $share->relationLoaded('schedules') ? $share->schedules->map(fn ($s) => ['id' => $s->uuid, 'frequency' => $s->frequency, 'enabled' => $s->enabled, 'next_run_at' => $s->next_run_at?->toIso8601String(), 'recipients' => count((array) $s->recipients)])->values()->all() : [],
        ];
    }
}
