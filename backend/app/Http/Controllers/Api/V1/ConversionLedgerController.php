<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Conversions\ConversionCredentials;
use App\Domain\Conversions\ConversionEvent;
use App\Domain\Conversions\ExporterRegistry;
use App\Domain\Conversions\OutcomeCapabilities;
use App\Domain\Conversions\OutcomeGate;
use App\Http\Controllers\Controller;
use App\Jobs\SendConversionExport;
use App\Models\ConversionExport;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The outcome-feedback ledger: every qualified / appointment / sale outcome, whether it may go back to the ad
 * platform that produced the lead, what a send would contain, and what the platform answered.
 *
 * Reads and one retry. It cannot switch a platform on — that is the owner's console decision — and it never
 * returns an identifier: a lead is shown by the name the workspace already sees on its own leads list.
 */
class ConversionLedgerController extends Controller
{
    private const PER_PAGE = 25;

    public function capabilities(Request $request)
    {
        $this->authorize('export', Lead::class);

        return ApiResponse::success([
            'matrix' => OutcomeCapabilities::matrix(),
            'events' => ConversionEvent::values(),
        ]);
    }

    public function index(Request $request)
    {
        $this->authorize('export', Lead::class);

        $filters = $request->validate([
            'platform' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:40'],
            'event' => ['nullable', 'string', 'in:'.implode(',', ConversionEvent::values())],
            'project_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = ConversionExport::query()
            ->when($filters['platform'] ?? null, fn ($q, $v) => $q->where('platform', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['event'] ?? null, fn ($q, $v) => $q->where('event', $v))
            ->when($filters['project_id'] ?? null, fn ($q, $v) => $q->whereHas('lead.project', fn ($p) => $p->where('uuid', $v)));

        // One grouped query for the totals the chips show — never a count per status.
        $totals = (clone $query)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);

        $page = $query->with(['lead:id,uuid,full_name,project_id', 'lead.project:id,uuid,name'])
            ->withCount('attempts')
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? self::PER_PAGE));

        return ApiResponse::success([
            'items' => $page->getCollection()->map(fn (ConversionExport $e) => $this->row($e))->values(),
            'totals' => $totals,
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $eventId)
    {
        $this->authorize('export', Lead::class);

        $export = $this->find($eventId);

        return ApiResponse::success([
            'item' => $this->row($export->loadCount('attempts')),
            'preview' => $this->preview($export),
            'attempts' => $export->attempts()->orderByDesc('attempted_at')->limit(20)->get()->map(fn ($a) => [
                'outcome' => $a->outcome,
                'http_status' => $a->http_status,
                'reason' => $a->reason,
                'response' => $a->response_excerpt,
                'at' => $a->attempted_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * Put a held-back or failed outcome back in the queue. It is re-judged first: if the gate would still hold it
     * (switched off, consent refused, event not confirmed) the answer says why and nothing is queued.
     */
    public function retry(Request $request, string $eventId)
    {
        $this->authorize('export', Lead::class);

        $export = $this->find($eventId);

        if (in_array($export->status, [ConversionExport::SENT, ConversionExport::SENDING], true)) {
            return ApiResponse::error('already_'.$export->status, null, 409);
        }

        $verdict = OutcomeGate::evaluate($export, $export->lead, ConversionCredentials::for($export->platform), checkCredentials: true);

        if ($verdict['status'] !== ConversionExport::PENDING) {
            $export->update(['status' => $verdict['status'], 'blocked_reason' => $verdict['reason'], 'consent_state' => OutcomeGate::consentState($export->lead)]);

            return ApiResponse::error((string) $verdict['reason'], ['reason' => ['outcomeLedger.reason.'.$verdict['reason']]], 422);
        }

        $export->update(['status' => ConversionExport::PENDING, 'blocked_reason' => null, 'last_error' => null]);
        SendConversionExport::dispatch($export->id);

        return ApiResponse::success(['item' => $this->row($export->fresh(['lead.project']))]);
    }

    private function find(string $eventId): ConversionExport
    {
        abort_unless(preg_match('/^mhtm_[a-f0-9]{32}$/', $eventId) === 1, 404);

        return ConversionExport::query()->with(['lead:id,uuid,full_name,project_id,tracking_consent,click_id,phone_normalized,phone,email,provider,provider_lead_id,first_name,last_name,budget_min,budget_max,deal_value_minor', 'lead.project:id,uuid,name'])
            ->where('event_id', $eventId)->firstOrFail();
    }

    /** What a send would carry: the shape only — event, fields, kinds of identifier, value and its basis. */
    private function preview(ConversionExport $export): array
    {
        $verdict = OutcomeGate::evaluate($export, $export->lead, ConversionCredentials::for($export->platform), checkCredentials: true);

        try {
            $shape = app(ExporterRegistry::class)->get($export->platform)->preview($export);
        } catch (Throwable) {
            $shape = null;
        }

        return [
            'event_id' => $export->externalEventId(),
            'event_name' => $shape['event'] ?? $export->event->standardName(),
            'fields' => $shape['fields_sent'] ?? [],
            'identifiers' => $shape['identifiers'] ?? [],
            'value' => $export->value,
            'currency' => $export->currency,
            'value_basis' => $export->value_basis,
            'consent_state' => OutcomeGate::consentState($export->lead),
            'would_send' => $verdict['status'] === ConversionExport::PENDING,
            'held_because' => $verdict['reason'],
            'capability' => OutcomeCapabilities::for($export->platform, $export->event)['state'],
        ];
    }

    /** @return array<string,mixed> */
    private function row(ConversionExport $e): array
    {
        return [
            'event_id' => $e->externalEventId(),
            'platform' => $e->platform,
            'event' => $e->event->value,
            'status' => $e->status,
            'reason' => $e->blocked_reason,
            'value' => $e->value,
            'currency' => $e->currency,
            'value_basis' => $e->value_basis,
            'consent_state' => $e->consent_state,
            'occurred_at' => $e->occurred_at?->toIso8601String(),
            'sent_at' => $e->sent_at?->toIso8601String(),
            'attempts' => (int) ($e->attempts_count ?? $e->attempts),
            'lead' => $e->lead ? ['id' => $e->lead->uuid, 'name' => $e->lead->full_name] : null,
            'project' => $e->lead?->project ? ['id' => $e->lead->project->uuid, 'name' => $e->lead->project->name] : null,
        ];
    }
}
