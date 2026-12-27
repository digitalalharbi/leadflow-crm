<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\AdKpis;
use App\Domain\Campaigns\AdDetail;
use App\Domain\Campaigns\AdDiscovery;
use App\Domain\Campaigns\AdHierarchy;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Support\ApiResponse;
use App\Support\CsvWriter;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;

/**
 * The ad hierarchy by the platform's own ids: the rows of one level inside a branch (`source` and the levels above), and
 * one lead's own chain. Always limited to the leads the person may see.
 */
class AdHierarchyController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate([
            'level' => ['required', 'in:'.implode(',', [...AdHierarchy::LEVELS, 'registration', 'source'])],
            'hier' => ['nullable', 'array'],
            'hier.*' => ['nullable', 'string', 'max:191'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'quality' => ['nullable', 'boolean'],
        ]);
        $user = $request->user();
        $scoped = fn () => Lead::query()->visibleTo($user);
        $hier = $data['hier'] ?? [];

        if ($data['level'] === 'source') {
            return ApiResponse::success(['level' => 'source', 'rows' => AdHierarchy::sources($scoped, $data['date_from'] ?? null, $data['date_to'] ?? null)]);
        }

        if ($data['level'] === 'registration') {
            return ApiResponse::success(['level' => 'registration', 'rows' => AdHierarchy::registrations($scoped, $hier)]);
        }

        return ApiResponse::success([
            'level' => $data['level'],
            'rows' => AdHierarchy::rows($scoped, $data['level'], $hier, $data['date_from'] ?? null, $data['date_to'] ?? null, (bool) ($data['quality'] ?? false)),
        ]);
    }

    /** What a branch became, from its leads to its sales; each number is the length of the list its link opens. */
    public function path(Request $request)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate([
            'hier' => ['nullable', 'array'],
            'hier.*' => ['nullable', 'string', 'max:191'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);
        $user = $request->user();

        return ApiResponse::success(AdHierarchy::path(fn () => Lead::query()->visibleTo($user), $data['hier'] ?? [], $data['date_from'] ?? null, $data['date_to'] ?? null));
    }

    /** The ad figures of the registry per campaign, ad set or ad for a period; a dash with its reason where there is no figure. */
    public function kpis(Request $request)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate([
            'level' => ['required', 'in:campaign,ad_set,ad'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'platform' => ['nullable', 'string', 'max:24'],
            'breakdown' => ['nullable', 'boolean'],
        ]);

        return ApiResponse::success(['level' => $data['level'], 'rows' => AdKpis::rows($request->user(), $data['level'], $data['from'], $data['to'], $data['platform'] ?? null, (bool) ($data['breakdown'] ?? false))]);
    }

    /** Sources that bring unqualified leads, content shared by several ads, and direct apart from unknown. */
    public function discovery(Request $request)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365'], 'compare' => ['nullable', 'boolean']]);
        $days = (int) ($data['days'] ?? 30);
        $from = WorkspaceDay::daysAgo($days - 1);
        $out = AdDiscovery::build($request->user(), $from, now());

        // The window just before, in the same length. The key exists only when asked (comparison off = no key); a window with no leads is null, not zero.
        if ($request->boolean('compare')) {
            $before = AdDiscovery::originSplit($request->user(), $from->copy()->subDays($days), $from->copy()->subSecond());
            $out['previous'] = ['origin_split' => $before['total'] > 0 ? array_map(fn ($k) => $before[$k]['count'], ['attributed' => 'attributed', 'direct' => 'direct', 'unknown' => 'unknown']) + ['total' => $before['total']] : null];
        }

        return ApiResponse::success($out);
    }

    /** Content compared by what is stored: format, call to action, text length. */
    public function contentCompare(Request $request)
    {
        $this->authorize('export', Lead::class);
        $days = max(1, min(365, (int) $request->input('days', 30)));

        return ApiResponse::success(['traits' => AdDiscovery::contentTraits($request->user(), WorkspaceDay::daysAgo($days - 1), now())]);
    }

    /** What discovery shows, as one file: a line per unqualified source, per shared content and per origin class, each with the number its list opens. */
    public function exportDiscovery(Request $request)
    {
        $this->authorize('export', Lead::class);
        $days = max(1, min(365, (int) $request->input('days', 30)));
        $d = AdDiscovery::build($request->user(), WorkspaceDay::daysAgo($days - 1), now());

        return response()->streamDownload(function () use ($d) {
            $out = fopen('php://output', 'w');
            $csv = CsvWriter::open($out);
            $csv->writeRow(['Section', 'Item', 'Leads', 'Qualified', 'Share %', 'Fatigue %', 'Ads', 'List']);
            foreach ($d['unqualified_sources'] as $r) {
                $csv->writeRow(['unqualified_source', $r['source'], $r['leads'], $r['qualified'], $r['qualified_share'] ?? '', '', '', $r['href']]);
            }
            foreach ($d['content'] as $r) {
                $csv->writeRow(['content', $r['name'] ?? $r['creative_id'], $r['leads'], $r['qualified'], '', $r['fatigue'] ?? '', $r['ads'], $r['href']]);
            }
            foreach (['attributed', 'direct', 'unknown'] as $k) {
                $csv->writeRow(['origin', $k, $d['origin_split'][$k]['count'], '', '', '', '', $d['origin_split'][$k]['href']]);
            }
            fclose($out);
        }, 'ad-discovery-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** One synced ad by its platform id: preview, budget, schedule, daily spend and what the platform can give. Not found for another workspace's ad. */
    public function attribution(Request $request)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate(['source' => ['required', 'string', 'max:24'], 'ad' => ['required', 'string', 'max:191'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $user = $request->user();

        return ApiResponse::success(['attribution' => AdHierarchy::attribution(fn () => Lead::query()->visibleTo($user), ['source' => $data['source'], 'ad' => $data['ad']], $data['from'] ?? null, $data['to'] ?? null)]);
    }

    public function detail(Request $request)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate(['source' => ['required', 'string', 'max:24'], 'ad' => ['required', 'string', 'max:191'], 'days' => ['nullable', 'integer', 'min:1', 'max:90']]);
        $ad = AdDetail::find($data['source'], $data['ad']);
        abort_if($ad === null, 404);

        return ApiResponse::success(['ad' => AdDetail::present($ad, (int) ($data['days'] ?? 30))]);
    }

    public function chain(Request $request, string $uuid)
    {
        $lead = Lead::query()->visibleTo($request->user())->where('leads.uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);

        return ApiResponse::success(['chain' => AdHierarchy::chain($lead)]);
    }
}
