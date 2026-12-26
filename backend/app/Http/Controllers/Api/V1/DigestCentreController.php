<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\KpiRegistry;
use App\Domain\Digest\DigestCentre;
use App\Domain\Digest\DigestComposer;
use App\Http\Controllers\Controller;
use App\Models\EmailDelivery;
use App\Models\Project;
use App\Models\TenantSetting;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The summaries centre: what the workspace allows (which summaries, when, for which roles, how much detail) and the log
 * of what was sent, delivered and failed. Reading is for whoever may see the workspace's settings; changing is the
 * admin's, because it decides what goes to people's inboxes, and every change is on the audit trail. A failed summary is
 * tried again through the delivery log's own retry, which sends it once more and never twice.
 */
class DigestCentreController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function show(Request $request)
    {
        $this->authorize('update', $request->user()->tenant);

        return ApiResponse::success($this->present());
    }

    public function update(Request $request)
    {
        $this->authorize('update', $request->user()->tenant);

        $data = $request->validate([
            'kinds' => ['sometimes', 'array'],
            'kinds.*' => ['boolean'],
            'send_hour' => ['sometimes', 'integer', 'between:0,23'],
            'timezone' => ['sometimes', 'nullable', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', Rule::in(DigestCentre::roleKeys())],
            'detail' => ['sometimes', Rule::in(DigestCentre::DETAIL)],
            'kpis' => ['sometimes', 'array', 'max:'.DigestCentre::MAX_KPIS],
            'kpis.*' => ['string', Rule::in(DigestCentre::kpiKeys())],
            // Only a project of this workspace: the lookup is tenant-scoped, so another workspace's id is not found.
            'project' => ['sometimes', 'nullable', 'uuid', Rule::exists('projects', 'uuid')->where('tenant_id', $request->user()->tenant_id)],
        ]);

        $settings = TenantSetting::query()->firstOrFail();
        $before = DigestCentre::for($settings);
        $merged = array_replace($before, array_intersect_key($data, $before));

        if (isset($data['kinds'])) {
            $merged['kinds'] = array_replace($before['kinds'], array_intersect_key($data['kinds'], $before['kinds']));
        }

        $settings->update(['digest_centre' => DigestCentre::normalise($merged)]);
        $this->audit->log('digest_centre.updated', $request->user(), $request->user()->tenant, ['before' => $before, 'after' => DigestCentre::for($settings->fresh())]);

        return ApiResponse::success($this->present());
    }

    /**
     * What a summary would look like with these choices, for the person asking, before anything is saved or sent.
     * Nothing is written and nothing leaves: it is composed for the admin's own view of the workspace.
     */
    public function preview(Request $request, DigestComposer $composer)
    {
        $this->authorize('update', $request->user()->tenant);

        $data = $request->validate([
            'kind' => ['required', Rule::in(DigestCentre::KINDS)],
            'detail' => ['sometimes', Rule::in(DigestCentre::DETAIL)],
            'kpis' => ['sometimes', 'array', 'max:'.DigestCentre::MAX_KPIS],
            'kpis.*' => ['string', Rule::in(DigestCentre::kpiKeys())],
            'project' => ['sometimes', 'nullable', 'uuid', Rule::exists('projects', 'uuid')->where('tenant_id', $request->user()->tenant_id)],
        ]);

        $centre = DigestCentre::normalise(array_replace(DigestCentre::for(TenantSetting::query()->first()), array_intersect_key($data, array_flip(['detail', 'kpis', 'project']))));
        $user = $request->user();
        $digest = DigestCentre::build($centre, $user, fn () => $composer->compose($data['kind'], $user));

        return ApiResponse::success(['title' => $digest['title'] ?? null, 'period' => $digest['period'] ?? null, 'stats' => $digest['stats'] ?? [], 'lists' => $digest['lists'] ?? []]);
    }

    /** @return array<string,mixed> */
    private function present(): array
    {
        $settings = TenantSetting::query()->first();
        $centre = DigestCentre::for($settings);

        $digests = EmailDelivery::query()->where('kind', 'like', 'digest.%')->latest('id')->limit(40)->get();
        $counts = EmailDelivery::query()->where('kind', 'like', 'digest.%')->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'centre' => $centre,
            'effective_timezone' => $centre['timezone'] ?: ($settings?->timezone ?: 'Asia/Riyadh'),
            'options' => [
                'kinds' => DigestCentre::KINDS, 'roles' => DigestCentre::roleKeys(), 'detail' => DigestCentre::DETAIL,
                'kpis' => collect(KpiRegistry::all())->filter(fn (array $k) => in_array($k['key'], DigestCentre::kpiKeys(), true))->map(fn (array $k) => ['key' => $k['key'], 'label' => $k['label']])->values()->all(),
                'projects' => Project::query()->orderBy('name')->limit(24)->get(['uuid', 'name'])->map(fn ($p) => ['id' => $p->uuid, 'name' => $p->name])->all(),
            ],
            'counts' => $counts,
            'log' => $digests->map(fn (EmailDelivery $d) => [
                'id' => $d->uuid,
                'kind' => substr((string) $d->kind, strlen('digest.')),
                'to' => $d->to_email,
                'status' => $d->status,
                'attempts' => $d->attempts,
                'error' => $d->last_error,
                'created_at' => $d->created_at?->toIso8601String(),
                'sent_at' => $d->sent_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
