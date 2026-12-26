<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunSourceCatchup;
use App\Models\Integration;
use App\Models\IntegrationCatchup;
use App\Services\AuditLogger;
use App\Services\Integrations\SourceCatchUp;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Retrospective catch-up of one lead source since a chosen date: start it, watch it, resume it. Everything is found
 * through the integration under the workspace's own scope, so another workspace's source or catch-up is simply not found.
 * Status: AWAITING_CREDENTIALS for every provider (never run against a real platform).
 */
class IntegrationCatchupController extends Controller
{
    public function __construct(private readonly SourceCatchUp $catchUp, private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    public function index(string $uuid)
    {
        $integration = Integration::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $integration);

        $rows = IntegrationCatchup::query()->where('integration_id', $integration->id)->orderByDesc('id')->limit(5)->get();

        return ApiResponse::success([
            'supported' => $this->catchUp->supports($integration),
            'max_days' => SourceCatchUp::MAX_DAYS,
            'catchups' => $rows->map(fn (IntegrationCatchup $c) => $this->shape($c))->values(),
        ]);
    }

    public function store(Request $request, string $uuid)
    {
        $integration = Integration::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $integration);

        $data = $request->validate([
            'since' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.now()->subDays(SourceCatchUp::MAX_DAYS)->toDateString()],
        ]);

        if (! $this->catchUp->supports($integration)) {
            return ApiResponse::error('This source cannot be read back by date.', null, 422);
        }

        if (! $integration->is_active) {
            return ApiResponse::error('The source is paused.', null, 422);
        }

        $running = IntegrationCatchup::query()->where('integration_id', $integration->id)->whereIn('status', [IntegrationCatchup::QUEUED, IntegrationCatchup::RUNNING])->get()->first(fn (IntegrationCatchup $c) => ! $c->isStalled());

        if ($running) {
            return ApiResponse::error('A catch-up is already running for this source.', $this->shape($running), 409);
        }

        $catchup = IntegrationCatchup::create([
            'integration_id' => $integration->id,
            'requested_by' => $request->user()->id,
            'since_at' => CarbonImmutable::parse($data['since'], config('app.timezone'))->startOfDay(),
            'status' => IntegrationCatchup::QUEUED,
        ]);

        RunSourceCatchup::dispatch($this->context->get()->id, $catchup->id);
        $this->audit->log('integration.catchup_requested', $request->user(), $integration, ['provider' => $integration->provider->value, 'since' => $data['since']]);

        return ApiResponse::success($this->shape($catchup), 'queued', 202);
    }

    /** Starts a failed or stalled catch-up again from its checkpoint, not from its date. */
    public function resume(Request $request, string $uuid, string $catchup)
    {
        $integration = Integration::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $integration);

        $row = IntegrationCatchup::query()->where('integration_id', $integration->id)->where('uuid', $catchup)->firstOrFail();

        if (! (in_array($row->status, [IntegrationCatchup::FAILED, IntegrationCatchup::UNRECONCILED], true) || $row->isStalled())) {
            return ApiResponse::error('Only a stopped catch-up can be resumed.', $this->shape($row), 409);
        }

        $row->forceFill(['status' => IntegrationCatchup::QUEUED, 'last_error' => null, 'finished_at' => null])->save();
        RunSourceCatchup::dispatch($this->context->get()->id, $row->id);
        $this->audit->log('integration.catchup_resumed', $request->user(), $integration, ['provider' => $integration->provider->value]);

        return ApiResponse::success($this->shape($row), 'queued', 202);
    }

    /** Counts, dates and a reason code, never a row's contents and never the platform's own message. */
    private function shape(IntegrationCatchup $c): array
    {
        $before = $c->before_counts['leads'] ?? null;
        $after = $c->after_counts['leads'] ?? null;

        return [
            'id' => $c->uuid,
            'status' => $c->isStalled() ? 'stalled' : $c->status,
            'since' => $c->since_at?->toDateString(),
            'checkpoint_at' => $c->checkpoint_at?->toIso8601String(),
            'fetched' => $c->fetched,
            'processed' => $c->processed,
            'progress' => $c->fetched > 0 ? min(100, (int) round($c->processed / $c->fetched * 100)) : null,
            'created' => $c->created,
            'duplicates' => $c->duplicates,
            'skipped' => $c->skipped,
            'failed' => $c->failed,
            'attempts' => $c->attempts,
            'before' => $c->before_counts,
            'after' => $c->after_counts,
            'new_leads' => $before !== null && $after !== null ? $after - $before : null,
            // True only when the rows the source returned all ended somewhere; false means the numbers do not close, never a quiet "done".
            'reconciled' => $c->status === IntegrationCatchup::DONE ? true : ($c->status === IntegrationCatchup::UNRECONCILED ? false : null),
            'error' => $c->last_error,
            'started_at' => $c->started_at?->toIso8601String(),
            'finished_at' => $c->finished_at?->toIso8601String(),
        ];
    }
}
