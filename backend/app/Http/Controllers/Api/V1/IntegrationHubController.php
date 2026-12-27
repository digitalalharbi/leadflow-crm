<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integrations\DeadLetters;
use App\Domain\Integrations\IntegrationHub;
use App\Domain\Integrations\NonAdSources;
use App\Domain\Integrations\SourceCoverage;
use App\Domain\Integrations\SourceLifecycle;
use App\Domain\Integrations\SourceQuestions;
use App\Domain\LeadSources\FormCatalog;
use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;

/**
 * The one board for integrations: every channel, what failed, and trying it again.
 *
 * Admin-only like every integration screen. Everything it reads is tenant-scoped, and a retry can
 * only reach a row of the caller's own company.
 */
class IntegrationHubController extends Controller
{
    public function __construct(private IntegrationHub $hub, private AuditLogger $audit) {}

    public function show()
    {
        $this->authorize('viewAny', Integration::class);

        $channels = $this->hub->channels();

        $days = (int) request()->integer('days', 30) ?: 30;
        $project = request()->validate(['project_id' => ['nullable', 'uuid']])['project_id'] ?? null;

        return ApiResponse::success([
            'channels' => $channels,
            'failed_total' => array_sum(array_column($channels, 'failed')),
            'summary' => $this->hub->summary($days),
            'command' => $this->hub->command($channels, $days),
            'project' => $project ? $this->hub->projectIntake($project, $days) : null,
        ]);
    }

    public function failures(Request $request)
    {
        $this->authorize('viewAny', Integration::class);

        $data = $request->validate(['channel' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/']]);

        return ApiResponse::success(['failures' => $this->hub->failures($data['channel'] ?? null)]);
    }

    /** What each source delivered, refused and still holds: the numbers behind its card, checkable against the lists they open. */
    public function coverage(Request $request, SourceCoverage $coverage)
    {
        $this->authorize('viewAny', Integration::class);

        $data = $request->validate([
            'channel' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        return ApiResponse::success(['coverage' => $coverage->read($data['channel'] ?? null, (int) ($data['days'] ?? 30))]);
    }

    /** The four sources that need no platform keys (site, external CRM, QR and smart links, API key), each in one shape. */
    public function sources(Request $request, NonAdSources $sources)
    {
        $this->authorize('viewAny', Integration::class);

        $data = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']]);

        return ApiResponse::success(['sources' => $sources->read((int) ($data['days'] ?? 30))]);
    }

    /** The questions a source's forms asked and how they were answered, as the platform named them. */
    public function questions(Request $request, SourceQuestions $questions)
    {
        $this->authorize('viewAny', Integration::class);

        $data = $request->validate([
            'channel' => ['required', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        return ApiResponse::success(['questions' => $questions->read($data['channel'], (int) ($data['days'] ?? 30))]);
    }

    /** Forms whose leads arrived with no mapping: a queue that empties only when somebody ties the form to a project. */
    public function unmappedForms(FormCatalog $catalog)
    {
        $this->authorize('viewAny', Integration::class);
        $forms = $catalog->unmapped();

        return ApiResponse::success(['forms' => $forms, 'total' => count($forms), 'leads' => array_sum(array_column($forms, 'leads'))]);
    }

    public function retry(Request $request, TenantContext $context)
    {
        $this->authorize('create', Integration::class);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.IntegrationHub::MAX_BULK],
            'ids.*' => ['required', 'string', 'max:80'],
        ]);

        $results = [];

        foreach (array_values(array_unique($data['ids'])) as $id) {
            $results[] = $this->hub->retry($id, $context);
        }

        $this->audit->log('integration.hub_retried', $request->user(), null, [
            'requested' => count($results),
            'done' => count(array_filter($results, fn ($r) => $r['ok'])),
        ]);

        return ApiResponse::success(['results' => $results]);
    }

    /** Connect, probe, sync, errors and retry for every source that is not an ad platform: one honest word each, this workspace's state. */
    public function lifecycle(SourceLifecycle $lifecycle)
    {
        $this->authorize('viewAny', Integration::class);

        return ApiResponse::success(['sources' => $lifecycle->read()]);
    }

    /** Rows a source delivered that stayed unreadable after five tries, one by one with the reason. */
    public function deadLetters(Request $request, DeadLetters $dead)
    {
        $this->authorize('viewAny', Integration::class);
        $data = $request->validate(['channel' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/']]);

        return ApiResponse::success(['dead_letters' => $dead->list($data['channel'] ?? null)]);
    }

    /** Try dead rows again by pulling their source; what was already taken is skipped, so nothing is created twice. */
    public function retryDeadLetters(Request $request, DeadLetters $dead)
    {
        $this->authorize('create', Integration::class);

        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:'.IntegrationHub::MAX_BULK], 'ids.*' => ['required', 'string', 'max:200']]);
        $results = array_map(fn ($id) => $dead->retry($id), array_values(array_unique($data['ids'])));

        $this->audit->log('integration.dead_letters_retried', $request->user(), null, [
            'requested' => count($results),
            'done' => count(array_filter($results, fn ($r) => $r['ok'])),
        ]);

        return ApiResponse::success(['results' => $results]);
    }
}
