<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Campaigns\QualityBreakdown;
use App\Domain\Reports\AnalyticsBoards;
use App\Domain\Reports\LiveReport;
use App\Domain\Reports\ReportTemplates;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Project;
use App\Models\ReportShare;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The analytics screen's platform, campaign, source and loss-reason boards, built by the very code a live or a saved
 * report is built by (`LiveReport`), over an unsaved report that exists for this one request. So a figure on the screen is
 * the figure in a link, and the screen's filters (period, project, platform, owner) are applied on the server.
 *
 * Who may ask: whoever may export leads (the same rule as every other report endpoint). Cost sections are built only for
 * a person with `spend.view` and revenue only for `revenue.view`; a section the person may not see is never built. With
 * one person's leads chosen no money is built at all, because spend belongs to a campaign, not to a person.
 * Everything starts from the workspace's own leads (tenant scope, project scope) and a project or owner named here is looked
 * up inside the workspace, so another workspace's id is a 404.
 */
class ReportBoardsController extends Controller
{
    /** What this endpoint can build: the legacy tabs that now run on the shared boards. */
    public const SECTIONS = ['platforms', 'campaigns', 'sources', 'loss_reasons', 'team', 'funnel', 'quality', 'marketing_sales', 'content', 'site', 'sales_funnel', 'insights', 'recommendations'];

    public function __invoke(Request $request)
    {
        $this->authorize('export', Lead::class);
        $user = $request->user();
        abort_if($user->isExternal(), 403);

        $data = $request->validate([
            'sections' => ['required', 'array', 'min:1', 'max:10'],
            // How the two chain sections are cut; a saved or live report carries the default.
            'level' => ['nullable', Rule::in(QualityBreakdown::LEVELS)], 'group' => ['nullable', Rule::in(AnalyticsBoards::GROUPS)],
            'sections.*' => ['string', Rule::in(self::SECTIONS)],
            'date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'project_id' => ['nullable', 'uuid'],
            'platform' => ['nullable', 'array', 'max:12'], 'platform.*' => ['string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'assigned_to' => ['nullable', 'uuid'],
            'compare' => ['nullable', 'boolean'],
        ]);

        $project = isset($data['project_id']) ? Project::query()->where('uuid', $data['project_id'])->firstOrFail() : null;
        // Users are not tenant-scoped by the model (login must find them): the workspace is named, or another workspace's person would resolve.
        $owner = isset($data['assigned_to']) ? User::query()->where('tenant_id', app(TenantContext::class)->id())->where('uuid', $data['assigned_to'])->firstOrFail() : null;

        $filters = array_filter([
            'platforms' => array_values($data['platform'] ?? []) ?: null,
            'owner' => $owner?->id,
            'level' => $data['level'] ?? null,
            'group' => $data['group'] ?? null,
        ]);
        if (isset($data['date_from'], $data['date_to'])) {
            abort_if(CarbonImmutable::parse($data['date_from'])->diffInDays(CarbonImmutable::parse($data['date_to'])) > 365, 422, 'A report covers at most a year.');
            $filters += ['from' => $data['date_from'], 'to' => $data['date_to']];
        }

        $sees = fn (string $section) => Permissions::sees($user, "report.section.{$section}");
        $money = $owner === null && Permissions::has($user, 'spend.view') ? ['kpi_cost'] : [];
        $money = array_merge($money, $owner === null && Permissions::has($user, 'revenue.view') ? ['kpi_revenue'] : []);
        $keys = array_values(array_unique(array_merge($data['sections'], $money)));
        $layout = array_map(fn (string $key) => ['key' => $key, 'on' => true, 'visible_to' => 'public', 'days' => null], $keys);

        $share = new ReportShare([
            'name' => 'analytics', 'template' => 'management', 'sections' => ReportTemplates::normalise(array_fill_keys($keys, true)),
            'layout' => ReportTemplates::normaliseLayout($layout, 'management'),
            'compare' => (bool) ($data['compare'] ?? false), 'days' => $data['days'] ?? 30, 'filters' => $filters,
            'project_id' => $project?->id, 'partner_id' => null, 'refresh_seconds' => 60,
        ]);
        $withheld = array_values(array_filter($data['sections'], fn (string $s) => ! $sees($s)));

        return ApiResponse::success(app(LiveReport::class)->build($share->setRelation('tenant', $user->tenant), 'team', $sees) + ['withheld' => $withheld]);
    }
}
