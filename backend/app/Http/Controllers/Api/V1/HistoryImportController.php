<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Imports\HistoryImportLedger;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessLeadImport;
use App\Models\Import;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * History import: analyse, approve, roll back. Admin only, and only in a workspace the platform owner has named for it.
 * Nothing is filed before a person has seen the analysis and approved it.
 */
class HistoryImportController extends Controller
{
    public function __construct(private readonly HistoryImportLedger $ledger, private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** Whether this person may use the history import here: an admin of a workspace the platform owner named. Nothing else on the screen depends on more. */
    public function status(Request $request)
    {
        $tenant = $this->context->get();

        return ApiResponse::success(['enabled' => $tenant !== null && $request->user()->isAdmin() && $this->ledger->allowed($tenant)]);
    }

    public function dryRun(Request $request, string $uuid)
    {
        $import = $this->import($request, $uuid);

        if ($import->status === Import::PROCESSING || $import->status === Import::COMPLETED) {
            return ApiResponse::error('This import has already been filed.', null, 409);
        }

        $data = $request->validate([
            'mapping' => ['required', 'array', 'min:1', 'max:200'],
            'mapping.*' => ['required', 'string', Rule::in(['phone', 'received_at', 'full_name', 'first_name', 'last_name', 'email', 'city', 'platform', 'source', 'campaign_name', 'adset_name', 'ad_name'])],
        ]);

        if (! in_array('phone', $data['mapping'], true) || ! in_array('received_at', $data['mapping'], true)) {
            return ApiResponse::error('A history import needs the phone and the date of each enquiry.', null, 422);
        }

        $import->forceFill(['kind' => Import::HISTORY, 'mapping' => $data['mapping'], 'approved_at' => null, 'approved_by' => null])->save();
        $report = $this->ledger->dryRun($import);

        if (isset($report['error'])) {
            return ApiResponse::error('The uploaded file is no longer available.', null, 410);
        }

        $import->forceFill(['dry_run_report' => $report, 'dry_run_at' => now()])->save();
        $this->audit->log('import.history_analysed', $request->user(), $import, ['rows' => $report['rows']]);

        return ApiResponse::success(['report' => $report, 'approved' => false]);
    }

    /** The outcome against the file, read only. */
    public function reconcile(Request $request, string $uuid)
    {
        return ApiResponse::success(['report' => $this->ledger->reconcile($this->import($request, $uuid))]);
    }

    public function approve(Request $request, string $uuid)
    {
        $import = $this->import($request, $uuid);

        if ($import->dry_run_report === null || $import->kind !== Import::HISTORY) {
            return ApiResponse::error('Analyse the file first; nothing is filed without it.', null, 409);
        }

        if ($import->approved_at !== null || $import->status === Import::PROCESSING || $import->status === Import::COMPLETED) {
            return ApiResponse::error('This import was already approved.', null, 409);
        }

        $import->forceFill(['approved_at' => now(), 'approved_by' => $request->user()->id, 'status' => Import::PROCESSING])->save();
        $this->audit->log('import.history_approved', $request->user(), $import, ['valid' => $import->dry_run_report['valid'] ?? null]);
        ProcessLeadImport::dispatch($import->id, $import->tenant_id)->onQueue('heavy');

        return ApiResponse::success(['approved' => true], 'Filing started.');
    }

    public function rollback(Request $request, string $uuid)
    {
        $import = $this->import($request, $uuid);

        if ($import->kind !== Import::HISTORY || $import->status !== Import::COMPLETED || $import->rolled_back_at !== null) {
            return ApiResponse::error('Only a finished history import can be rolled back, once.', null, 409);
        }

        $removed = $this->ledger->rollback($import);
        $this->audit->log('import.history_rolled_back', $request->user(), $import, ['leads' => $removed]);

        return ApiResponse::success(['rolled_back_leads' => $removed]);
    }

    private function import(Request $request, string $uuid): Import
    {
        $import = Import::where('uuid', $uuid)->firstOrFail();
        $this->authorize('process', $import);

        abort_unless($request->user()->isAdmin(), 403);
        abort_unless($this->context->get() !== null && $this->ledger->allowed($this->context->get()), 403, 'History import is not enabled for this workspace.');

        return $import;
    }
}
