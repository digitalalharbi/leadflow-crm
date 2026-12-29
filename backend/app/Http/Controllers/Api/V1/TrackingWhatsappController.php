<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\WhatsappMetrics;
use App\Domain\Tracking\WhatsappSimulator;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\TrackingLink;
use App\Models\WhatsappInboundMessage;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;

/** The WhatsApp side of tracking: the separate numbers, the latest real messages, and the simulation for a workspace not yet connected. */
class TrackingWhatsappController extends Controller
{
    public function __construct(private WhatsappMetrics $metrics, private WhatsappSimulator $simulator, private AuditLogger $audit) {}

    public function metrics(Request $request)
    {
        $this->authorize('viewAny', TrackingLink::class);

        $f = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365'], 'project_id' => ['nullable', 'uuid'], 'link_id' => ['nullable', 'uuid']]);
        $days = (int) ($f['days'] ?? 30);
        $project = isset($f['project_id']) ? Project::where('uuid', $f['project_id'])->firstOrFail() : null;
        $links = isset($f['link_id']) ? [TrackingLink::where('uuid', $f['link_id'])->firstOrFail()->id] : null;

        return ApiResponse::success($this->metrics->compute(WorkspaceDay::daysAgo($days - 1), WorkspaceDay::end(), $project?->id, $links));
    }

    /** The latest messages that really arrived (or, for a workspace not connected, the simulated ones, marked). Never a phone number. */
    public function inbound(Request $request)
    {
        $this->authorize('viewAny', TrackingLink::class);

        $test = $this->metrics->availability() !== 'connected';
        $rows = WhatsappInboundMessage::query()->where('is_test', $test)->with('link:id,uuid,name')->latest('received_at')->limit(20)->get()
            ->map(fn (WhatsappInboundMessage $m) => [
                'at' => $m->received_at->toIso8601String(), 'opens_conversation' => $m->opens_conversation, 'status' => $m->attribution_status, 'basis' => $m->attribution_basis,
                'link' => $m->link ? ['id' => $m->link->uuid, 'name' => $m->link->name] : null, 'is_test' => $m->is_test, 'lead_created' => $m->lead_created,
            ]);

        return ApiResponse::success(['messages' => $rows, 'availability' => $this->metrics->availability()]);
    }

    public function simulate(Request $request)
    {
        $this->authorize('create', TrackingLink::class);

        $data = $request->validate([
            'link_id' => ['nullable', 'uuid'], 'with_reference' => ['nullable', 'integer', 'min:0', 'max:50'], 'without_reference' => ['nullable', 'integer', 'min:0', 'max:50'], 'with_referral' => ['nullable', 'integer', 'min:0', 'max:50'],
        ]);
        $link = isset($data['link_id']) ? TrackingLink::where('uuid', $data['link_id'])->firstOrFail() : null;
        $result = $this->simulator->run($link, (int) ($data['with_reference'] ?? 0), (int) ($data['without_reference'] ?? 0), (int) ($data['with_referral'] ?? 0));
        $this->audit->log('tracking_whatsapp.simulated', $request->user(), null, ['after' => $result]);

        return ApiResponse::created($result);
    }

    public function clearSimulation(Request $request)
    {
        $this->authorize('create', TrackingLink::class);

        $deleted = $this->simulator->clear();
        $this->audit->log('tracking_whatsapp.simulation_cleared', $request->user(), null, ['before' => ['rows' => $deleted]]);

        return ApiResponse::success(['deleted' => $deleted]);
    }
}
