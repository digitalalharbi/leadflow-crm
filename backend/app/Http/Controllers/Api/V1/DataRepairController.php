<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Repairs\RepairCentre;
use App\Domain\Tracking\AttributionGaps;
use App\Domain\Tracking\AttributionRun;
use App\Domain\Tracking\PlatformCapabilities;
use App\Http\Controllers\Controller;
use App\Models\DataRepair;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The repair centre: what is wrong with historical data, what fixing it would write, and the press that writes it.
 *
 * Reading is for whoever may read the data-quality screen; applying and undoing is for the people who may reassign and
 * merge. Everything below runs in the signed-in person's workspace, so another workspace's rows are not reachable by any
 * key, and the uuid of a row elsewhere simply finds nothing.
 */
class DataRepairController extends Controller
{
    public function __construct(private RepairCentre $centre) {}

    public function summary(Request $request)
    {
        $this->authorize('export', Lead::class);

        return ApiResponse::success([
            'kinds' => $this->centre->summary($request->user()),
            'can_apply' => $request->user()->can('repair', Lead::class),
            'undo_days' => DataRepair::UNDO_DAYS,
        ]);
    }

    /** Why paid leads have no campaign: a count per cause and per source, from what each lead stored. Reads only. */
    public function attributionGaps(Request $request, AttributionGaps $gaps)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate(['platform' => ['nullable', 'string', 'in:'.implode(',', PlatformCapabilities::PAID)]]);

        return ApiResponse::success($gaps->report($data['platform'] ?? null));
    }

    /** What re-attributing from stored evidence would do, counted and shown against the report totals. Writes nothing. */
    public function attributionPreview(Request $request, AttributionRun $run)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate(['platform' => ['nullable', 'string', 'in:'.implode(',', PlatformCapabilities::PAID)]]);

        return ApiResponse::success($run->preview($data['platform'] ?? null) + ['can_apply' => $request->user()->can('repair', Lead::class)]);
    }

    /** Applies exactly the previewed run, after the person confirmed it. A preview that no longer matches the rows writes nothing. */
    public function attributionApply(Request $request, AttributionRun $run)
    {
        $this->authorize('repair', Lead::class);
        $data = $request->validate([
            'platform' => ['nullable', 'string', 'in:'.implode(',', PlatformCapabilities::PAID)],
            'confirm' => ['required', 'accepted'],
            'token' => ['required', 'string', 'size:40'],
        ]);

        $result = $run->apply($data['platform'] ?? null, $data['token'], $request->user());

        return $result['stale']
            ? ApiResponse::error('تغيّرت البيانات منذ المعاينة. عاين من جديد قبل التطبيق.', $result, 409)
            : ApiResponse::success($result);
    }

    public function preview(Request $request, string $kind)
    {
        $this->authorize('export', Lead::class);
        abort_unless(in_array($kind, $this->centre->keys(), true), 404);

        return ApiResponse::success($this->centre->preview($kind, $request->string('cursor')->toString() ?: null, $request->user()));
    }

    public function apply(Request $request, string $kind)
    {
        $this->authorize('repair', Lead::class);
        abort_unless(in_array($kind, $this->centre->keys(), true), 404);

        $data = $request->validate(['keys' => ['required', 'array', 'min:1', 'max:'.RepairCentre::MAX_APPLY], 'keys.*' => ['string', 'max:64']]);

        return ApiResponse::success($this->centre->apply($kind, $data['keys'], $request->user()));
    }

    /** What has been repaired in the last thirty days, newest first, with whether each can still be undone. */
    public function applied(Request $request)
    {
        $this->authorize('export', Lead::class);

        $rows = DataRepair::query()->with('appliedBy:id,name')->where('applied_at', '>=', now()->subDays(DataRepair::UNDO_DAYS))
            ->orderByDesc('applied_at')->orderByDesc('id')->limit(30)->get();

        return ApiResponse::success($rows->map(fn (DataRepair $r) => [
            'id' => $r->uuid,
            'kind' => $r->kind,
            'label' => $r->subject_label,
            'status' => $r->status,
            'fields' => collect((array) $r->edits)->pluck('field')->unique()->values()->all(),
            'by' => $r->appliedBy?->name,
            'applied_at' => $r->applied_at->toIso8601String(),
            'expires_at' => $r->expires_at->toIso8601String(),
            'can_undo' => $r->canUndo(),
        ])->values());
    }

    public function undo(Request $request, string $uuid)
    {
        $this->authorize('repair', Lead::class);

        $repair = DataRepair::query()->where('uuid', $uuid)->firstOrFail();

        try {
            return ApiResponse::success($this->centre->undo($repair, $request->user()));
        } catch (InvalidArgumentException) {
            return ApiResponse::error('إلغاء هذا التصحيح لم يعد متاحًا.', null, 409);
        }
    }
}
