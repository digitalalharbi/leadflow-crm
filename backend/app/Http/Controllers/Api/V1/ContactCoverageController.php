<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\ContactMetrics;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ContactCoverageController extends Controller
{
    public function __construct(private readonly ContactMetrics $metrics) {}

    /**
     * How the team works what arrives: coverage, reach, speed of the first attempt, follow-up discipline.
     * A person who does not see every lead gets the same board over their own leads only.
     */
    public function show(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $data = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'project' => ['sometimes', 'nullable', 'uuid'],
            'owner' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $to = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now();
        $from = isset($data['from'])
            ? Carbon::parse($data['from'])->startOfDay()
            : $to->copy()->subDays((int) ($data['days'] ?? 30))->startOfDay();

        // Someone who sees only their own leads cannot ask about a colleague's.
        $owner = $request->user()->seesAllLeads() ? ($data['owner'] ?? null) : null;

        return ApiResponse::success($this->metrics->build($request->user(), $from, $to, $data['project'] ?? null, $owner));
    }
}
