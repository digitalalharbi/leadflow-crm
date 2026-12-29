<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Campaigns\CampaignRevenue;
use App\Domain\RealEstate\RealEstateReport;
use App\Domain\RealEstate\SalesTemplate;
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
 * The real-estate sales report for the analytics screen, under the same filters (period, project, source,
 * owner) and the same permission rules as sales intelligence: cost figures need `spend.view`, revenue and
 * reservation values `revenue.view`, and a person who sees only their own leads sees figures over only those.
 * A project or owner named here is looked up inside the workspace, so another workspace's id is a 404.
 */
class RealEstateReportController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        abort_unless(Permissions::has($user, 'analytics.view'), 403);
        abort_if($user->isExternal(), 403);

        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'project_id' => ['nullable', 'uuid'], 'source' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'], 'owner_id' => ['nullable', 'uuid'],
            'stall_days' => ['nullable', 'integer', 'min:1', 'max:90'],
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
        $owner = isset($data['owner_id']) ? User::query()->where('tenant_id', app(TenantContext::class)->id())->where('uuid', $data['owner_id'])->firstOrFail() : null;
        $filters = new SalesFilters($from, $to, $project?->id, null, isset($data['source']) ? [$data['source']] : [], $owner?->id, $user);

        $costs = Permissions::has($user, 'spend.view') && $filters->costsApply();
        $earnings = Permissions::has($user, 'revenue.view');

        $spend = null;

        if ($costs) {
            $engine = (new CampaignRevenue($user))->build($from, $to, $project?->id, $data['source'] ?? null);
            $spend = SalesIntelligence::spendMaps($engine, $filters->platforms)['total'];
        }

        $stallDays = (int) ($data['stall_days'] ?? ($project && SalesTemplate::active($project) ? SalesTemplate::config($project)['stall_days'] : SalesTemplate::DEFAULTS['stall_days']));

        return ApiResponse::success([
            'report' => [
                'from' => WorkspaceDay::date($from), 'to' => WorkspaceDay::date($to),
                'currency' => app(TenantContext::class)->get()?->settings?->currency ?? 'SAR',
                'costs' => $costs, 'earnings' => $earnings,
                'template' => $project ? SalesTemplate::active($project) : null,
            ],
            'real_estate' => RealEstateReport::build($filters, $spend, $costs, $earnings, $stallDays),
        ]);
    }
}
