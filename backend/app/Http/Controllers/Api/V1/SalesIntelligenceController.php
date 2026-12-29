<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Campaigns\CampaignRevenue;
use App\Domain\Sales\SalesFilters;
use App\Domain\Sales\SalesIntelligence;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Sales intelligence on the analytics screen: the same figures a live report carries, from the same code, under the
 * filters the screen offers (period, project, source, owner).
 *
 * What a person may not see is not computed: cost figures need `spend.view`, revenue figures `revenue.view`, and a
 * person who sees only their own leads sees figures over only those. Every query starts from the workspace's own
 * leads, and a project or owner named here is looked up inside that workspace, so another workspace's id is a 404.
 */
class SalesIntelligenceController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        abort_unless(Permissions::has($user, 'analytics.view'), 403);
        // People are named here: it is the team's page, never an outside window's.
        abort_if($user->isExternal(), 403);

        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'project_id' => ['nullable', 'uuid'], 'source' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'], 'owner_id' => ['nullable', 'uuid'],
            'compare' => ['nullable', 'boolean'],
        ]);

        if (isset($data['from'], $data['to'])) {
            $from = CarbonImmutable::parse($data['from'], WorkspaceDay::zone())->startOfDay();
            $to = CarbonImmutable::parse($data['to'], WorkspaceDay::zone())->endOfDay();
            abort_if($from->diffInDays($to) > 365, 422, 'A report covers at most a year.');
        } else {
            $to = WorkspaceDay::today()->endOfDay();
            $from = $to->subDays(((int) ($data['days'] ?? 30)) - 1)->startOfDay();
        }

        $project = isset($data['project_id']) ? Project::query()->where('uuid', $data['project_id'])->firstOrFail() : null;
        // Users are not tenant-scoped by the model (login has to find them): the workspace is named here, or another workspace's person would resolve.
        $owner = isset($data['owner_id']) ? User::query()->where('tenant_id', app(TenantContext::class)->id())->where('uuid', $data['owner_id'])->firstOrFail() : null;
        $filters = new SalesFilters($from, $to, $project?->id, null, isset($data['source']) ? [$data['source']] : [], $owner?->id, $user);

        $costs = Permissions::has($user, 'spend.view') && $filters->costsApply();
        $earnings = Permissions::has($user, 'revenue.view');
        $compare = (bool) ($data['compare'] ?? true);

        $engine = $costs ? (new CampaignRevenue($user))->build($from, $to, $project?->id, $data['source'] ?? null) : null;
        $spend = $engine ? SalesIntelligence::spendMaps($engine, $filters->platforms) : ['total' => null, 'platform' => [], 'campaign' => []];
        $before = $filters->previous();
        $beforeSpend = $costs && $compare
            ? SalesIntelligence::spendMaps((new CampaignRevenue($user))->build($before->from, $before->to, $project?->id, $data['source'] ?? null), $filters->platforms)['total']
            : null;

        $cohort = $filters->cohort();
        $maps = ['platform' => $spend['platform'], 'campaign' => $spend['campaign'], 'rep' => []];

        return ApiResponse::success([
            'report' => [
                'from' => WorkspaceDay::date($from), 'to' => WorkspaceDay::date($to),
                'currency' => app(TenantContext::class)->get()?->settings?->currency ?? 'SAR',
                'compare' => $compare,
                'previous' => $compare ? ['from' => $before->from->toDateString(), 'to' => $before->to->toDateString()] : null,
                'costs' => $costs, 'earnings' => $earnings,
            ],
            'sales_intel' => [
                'figures' => SalesIntelligence::figures($cohort, $spend['total'], $costs, $earnings),
                'previous' => $compare ? SalesIntelligence::figures($before->cohort(), $beforeSpend, $costs, $earnings) : null,
            ],
            'sales_breakdown' => collect(SalesIntelligence::DIMENSIONS)->mapWithKeys(fn (string $by) => [$by => SalesIntelligence::breakdown($cohort, $by, $maps[$by], $costs, $earnings)])->all(),
            'loss_reasons' => SalesIntelligence::lossReasons($cohort),
            'automation_share' => SalesIntelligence::automationShare($filters),
        ]);
    }
}
