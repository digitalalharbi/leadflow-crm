<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integrations\SourceQuestions;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Support\ApiResponse;

/** What each registration of a lead answered on the platform's own form, kept apart per registration. */
class LeadSourceAnswersController extends Controller
{
    public function show(string $uuid, SourceQuestions $questions)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);

        return ApiResponse::success(['registrations' => $questions->forLead($lead)]);
    }
}
