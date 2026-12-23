<?php

namespace App\Jobs;

use App\Domain\Exports\ActingScope;
use App\Domain\Leads\BulkLeadActions;
use App\Models\Lead;
use App\Models\LeadBulkOperation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Works through the leads a person chose with "everything that matches", a few at a time, and keeps the count honest.
 *
 * Every lead is looked up again under the person's own limits (tenant, company, project, ownership) and goes through
 * the same rules as a single change, so what the background run may touch is exactly what the screen could have. A
 * lead that was deleted or moved out of reach since the click is counted as skipped, never changed.
 */
class RunLeadBulkOperation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /** How many leads between two progress writes. */
    private const CHUNK = 50;

    public function __construct(public int $operationId, public int $tenantId) {}

    public function handle(BulkLeadActions $actions, ActingScope $scope, AuditLogger $audit, TenantContext $context): void
    {
        $tenant = $context->withoutScope(fn () => Tenant::find($this->tenantId));

        if (! $tenant) {
            return;
        }

        $context->withTenant($tenant, function () use ($actions, $scope, $audit) {
            $operation = LeadBulkOperation::find($this->operationId);

            if (! $operation || $operation->status !== LeadBulkOperation::QUEUED) {
                return;
            }

            $user = User::find($operation->user_id);

            if (! $user || ! $user->is_active) {
                $operation->update(['status' => LeadBulkOperation::FAILED, 'error' => 'no_access', 'finished_at' => now()]);

                return;
            }

            $operation->update(['status' => LeadBulkOperation::RUNNING, 'started_at' => now()]);

            try {
                $this->run($operation, $user, $actions, $scope);
            } catch (\Throwable $e) {
                $reference = (string) Str::uuid();
                // The class and where, never the message: it can repeat a row, and a row is a customer.
                Log::error('lead.bulk.failed', ['operation' => $operation->uuid, 'reference' => $reference, 'exception' => $e::class, 'at' => $e->getFile().':'.$e->getLine()]);
                $operation->update(['status' => LeadBulkOperation::FAILED, 'error' => 'failed:'.$reference, 'finished_at' => now()]);

                return;
            }

            $operation->update(['status' => LeadBulkOperation::DONE, 'finished_at' => now()]);

            if ($operation->done > 0) {
                $actions->announce($user);
            }

            $audit->log('lead.bulk_'.$operation->action, $user, null, [
                'via' => 'filter', 'requested' => $operation->total, 'done' => $operation->done, 'skipped' => array_sum($operation->skipped ?? []),
            ]);
        });
    }

    private function run(LeadBulkOperation $operation, User $user, BulkLeadActions $actions, ActingScope $scope): void
    {
        $params = (array) $operation->params;
        $assignee = $operation->action === 'assign' ? $actions->assignee($user, $params['assigned_to'] ?? null) : null;

        $scope->run($user, $operation->company, function () use ($operation, $user, $actions, $params, $assignee) {
            $done = 0;
            $processed = 0;
            $skipped = [];

            foreach (array_chunk((array) $operation->lead_ids, self::CHUNK) as $chunk) {
                foreach ($chunk as $id) {
                    $lead = Lead::query()->visibleTo($user)->where('uuid', $id)->first();

                    try {
                        $outcome = $lead ? $actions->apply($lead, $operation->action, $params, $assignee, $user) : 'not_found';
                    } catch (\Throwable $e) {
                        // One lead failing must not stop the other four thousand; the class tells where, never whose.
                        Log::warning('lead.bulk.lead_failed', ['operation' => $operation->uuid, 'exception' => $e::class]);
                        $outcome = 'failed';
                    }

                    $outcome === BulkLeadActions::DONE ? $done++ : $skipped[$outcome] = ($skipped[$outcome] ?? 0) + 1;
                    $processed++;
                }

                $operation->update(['processed' => $processed, 'done' => $done, 'skipped' => $skipped]);
            }
        });
    }

    /** A run the queue gave up on must say so, and not stay "running" for ever. */
    public function failed(\Throwable $e): void
    {
        $tenant = app(TenantContext::class)->withoutScope(fn () => Tenant::find($this->tenantId));

        if (! $tenant) {
            return;
        }

        app(TenantContext::class)->withTenant($tenant, function () {
            LeadBulkOperation::whereKey($this->operationId)
                ->whereIn('status', [LeadBulkOperation::QUEUED, LeadBulkOperation::RUNNING])
                ->update(['status' => LeadBulkOperation::FAILED, 'error' => 'failed', 'finished_at' => now()]);
        });
    }
}
