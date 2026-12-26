<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Queues\QueueBoard;
use App\Domain\Queues\QueueRetry;
use App\Domain\Queues\StaleJobsReport;
use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Models\Tenant;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;

/** Job failures by class and queue, and queue depth. The platform's own: a workspace never reaches it. */
class QueueHealthController extends Controller
{
    public function show(QueueBoard $board)
    {
        return ApiResponse::success($board->report());
    }

    /**
     * What waits on one queue, by job class and kind (sender, safe, unknown). Read only: nothing is deleted or replayed
     * from here, and the choice of what to do stays with the owner.
     */
    public function stale(string $queue, StaleJobsReport $report)
    {
        abort_unless(in_array($queue, ['default', 'heavy', (string) config('leadflow_mail.queue', 'default')], true), 404);

        $data = $report->read($queue);

        if ($data !== null) {
            // The owner's last choice per class, read from the platform trail (the only place a decision is kept).
            $latest = PlatformAuditLog::query()->where('action', 'queue.stale_decision')->latest('id')->limit(200)->get()
                ->filter(fn ($row) => ($row->changes['queue'] ?? null) === $queue)
                ->unique(fn ($row) => $row->changes['job'] ?? '')
                ->mapWithKeys(fn ($row) => [($row->changes['job'] ?? '') => $row->changes['decision'] ?? null]);
            $data['classes'] = array_map(fn (array $c) => $c + ['decision' => $latest[$c['job']] ?? null], $data['classes']);
        }

        return ApiResponse::success(['report' => $data]);
    }

    /**
     * The owner's decision for one waiting class: keep it, or mark it for a later action. Nothing is deleted or replayed
     * from here; a later action is a separate request the owner confirms inside the product. Audited in the platform trail.
     */
    public function decideStale(Request $request, string $queue, PlatformAudit $audit)
    {
        abort_unless(in_array($queue, ['default', 'heavy', (string) config('leadflow_mail.queue', 'default')], true), 404);
        $data = $request->validate([
            'job' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_]+$/'],
            'decision' => ['required', 'in:keep,review_later'],
            'confirm' => ['required', 'accepted'],
        ]);

        $audit->log('queue.stale_decision', $request->user(), null, null, ['queue' => $queue, 'job' => $data['job'], 'decision' => $data['decision']]);

        return ApiResponse::success(['queue' => $queue, 'job' => $data['job'], 'decision' => $data['decision']]);
    }

    /**
     * Retry one job class's failures. Some jobs send to a customer, so the owner's explicit `confirm` is required (the
     * screen asks first); the action is audited with the class, queue and count, never a payload.
     */
    public function retry(Request $request, QueueRetry $retry, PlatformAudit $audit)
    {
        $data = $request->validate([
            'queue' => ['required', 'string', 'max:100'],
            'job' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_]+$/'],
            'confirm' => ['required', 'accepted'],
        ]);

        $count = $retry->run($data['queue'], $data['job']);
        $audit->log('queue.retry', $request->user(), null, null, ['queue' => $data['queue'], 'job' => $data['job'], 'retried' => $count]);

        return ApiResponse::success(['retried' => $count]);
    }

    /**
     * Puts one company's recent failed jobs back on their queues (at most 50, inside the board's window), owner only and
     * only after the screen asked. Only jobs the tag attributes to that company are touched; the audit row names the
     * company and the count, never a payload.
     */
    public function retryCompany(Request $request, string $uuid, QueueRetry $retry, PlatformAudit $audit)
    {
        $request->validate(['confirm' => ['required', 'accepted']]);

        $company = app(TenantContext::class)->withoutScope(fn () => Tenant::query()->where('uuid', $uuid)->firstOrFail());
        $count = $retry->run(null, null, $company->id);
        $audit->log('queue.retry_company', $request->user(), $company, null, ['retried' => $count]);

        return ApiResponse::success(['retried' => $count]);
    }
}
