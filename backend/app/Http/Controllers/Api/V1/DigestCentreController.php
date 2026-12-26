<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Digest\DigestCentre;
use App\Http\Controllers\Controller;
use App\Models\EmailDelivery;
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
            'options' => ['kinds' => DigestCentre::KINDS, 'roles' => DigestCentre::roleKeys(), 'detail' => DigestCentre::DETAIL],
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
