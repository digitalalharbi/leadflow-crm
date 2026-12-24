<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Sequences\ContactSequenceEngine;
use App\Domain\Sequences\SequenceMessage;
use App\Http\Controllers\Controller;
use App\Models\AutomationRule;
use App\Models\ContactSequence;
use App\Models\ContactSequenceRun;
use App\Models\Lead;
use App\Models\Project;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * The contact-attempt sequence of a workspace or of one project: how soon the first try is due, how long to wait
 * after each unanswered one, how many tries, and whether the waits stay inside working hours. Admins and managers
 * write it (the authority that writes rules); everyone who can see a lead sees where it stands.
 */
class ContactSequenceController extends Controller
{
    public function __construct(private ContactSequenceEngine $engine, private AuditLogger $audit) {}

    public function show(Request $request)
    {
        $this->authorize('viewAny', AutomationRule::class);

        $project = $this->project($request->query('project'));
        $sequence = ContactSequence::query()->where('project_id', $project?->id)->first();
        $user = $request->user();

        $runs = ContactSequenceRun::query()->whereHas('lead', fn ($q) => $q->visibleTo($user)
            ->when($project, fn ($inner) => $inner->where('project_id', $project->id)));

        $stats = (clone $runs)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return ApiResponse::success([
            'sequence' => $this->present($sequence, $project),
            // Where a project has no sequence of its own, the workspace's default is what applies.
            'inherits_default' => $project !== null && $sequence === null,
            'stats' => collect(['active', 'completed', 'stopped', 'exhausted', 'failed'])->mapWithKeys(fn ($k) => [$k => (int) ($stats[$k] ?? 0)])->all(),
        ]);
    }

    public function update(Request $request)
    {
        $this->authorize('create', AutomationRule::class);
        abort_if($request->user()->isProjectScoped(), 403, 'Sequences cover the whole company.');

        $data = $request->validate([
            'project' => ['nullable', 'uuid'],
            'is_enabled' => ['sometimes', 'boolean'],
            'first_due_minutes' => ['sometimes', 'integer', 'between:1,10080'],
            'gaps' => ['sometimes', 'array', 'min:1', 'max:8'],
            'gaps.*' => ['integer', 'between:5,43200'],
            'max_attempts' => ['sometimes', 'integer', 'between:1,15'],
            'working_hours_only' => ['sometimes', 'boolean'],
            'missed_grace_minutes' => ['sometimes', 'integer', 'between:5,1440'],
            'max_missed' => ['sometimes', 'integer', 'between:1,5'],
            'message_template' => ['sometimes', 'nullable', 'string', 'max:'.SequenceMessage::MAX_TEMPLATE, $this->placeholdersOk()],
            // One wording per attempt (index 0 is attempt 1); a null or blank entry means "use the general wording".
            'step_messages' => ['sometimes', 'nullable', 'array', 'max:15'],
            'step_messages.*' => ['nullable', 'string', 'max:'.SequenceMessage::MAX_TEMPLATE, $this->placeholdersOk()],
            // The line that tells a customer how to stop. It must name a word the inbound processor really honours.
            'opt_out_footer' => ['sometimes', 'nullable', 'string', 'max:'.SequenceMessage::MAX_FOOTER, fn ($attr, $value, $fail) => blank($value) || SequenceMessage::footerWorks((string) $value) ? null : $fail('The opt-out line must tell the customer a word that stops messages.')],
        ]);

        if (array_key_exists('step_messages', $data)) {
            // Stored as a plain list with the blanks kept as null (so attempt N stays attempt N), and no trailing blanks.
            $steps = array_map(fn ($text) => is_string($text) && trim($text) !== '' ? trim($text) : null, array_values((array) $data['step_messages']));

            while ($steps !== [] && end($steps) === null) {
                array_pop($steps);
            }

            $data['step_messages'] = $steps === [] ? null : $steps;
        }

        foreach (['message_template', 'opt_out_footer'] as $key) {
            if (array_key_exists($key, $data) && blank($data[$key])) {
                $data[$key] = null;
            }
        }

        $project = $this->project($data['project'] ?? null);
        unset($data['project']);

        $sequence = ContactSequence::query()->where('project_id', $project?->id)->first()
            ?? new ContactSequence(['project_id' => $project?->id, 'name' => $project ? 'تسلسل '.$project->name : 'تسلسل المتابعة', 'gaps' => ContactSequence::DEFAULT_GAPS]);

        $before = ['is_enabled' => (bool) $sequence->is_enabled, 'max_attempts' => $sequence->max_attempts, 'gaps' => $sequence->gaps];
        $sequence->fill($data);

        // A change to how it behaves is a new version; flipping it on or off is not.
        if ($sequence->exists && $sequence->isDirty(['first_due_minutes', 'gaps', 'max_attempts', 'working_hours_only', 'missed_grace_minutes', 'max_missed'])) {
            $sequence->version++;
        }

        $sequence->updated_by = $request->user()->id;
        $sequence->save();

        if (array_key_exists('is_enabled', $data) && ! $sequence->is_enabled && $before['is_enabled']) {
            $this->engine->disable($sequence);
        }

        $this->audit->log('contact_sequence.updated', $request->user(), $sequence, [
            'before' => $before,
            'after' => ['is_enabled' => (bool) $sequence->is_enabled, 'max_attempts' => $sequence->max_attempts, 'gaps' => $sequence->gaps],
            'project' => $project?->uuid,
        ]);

        return ApiResponse::success(['sequence' => $this->present($sequence->fresh(), $project)]);
    }

    /** Runs, newest first, for the leads this person may see. */
    public function runs(Request $request)
    {
        $this->authorize('viewAny', AutomationRule::class);

        $data = $request->validate(['status' => ['nullable', 'in:active,completed,stopped,exhausted,failed'], 'project' => ['nullable', 'uuid']]);
        $user = $request->user();
        $project = $this->project($data['project'] ?? null);

        $runs = ContactSequenceRun::query()
            ->whereHas('lead', fn ($q) => $q->visibleTo($user)->when($project, fn ($inner) => $inner->where('project_id', $project->id)))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(['lead:id,uuid,full_name,status', 'steps' => fn ($q) => $q->latest('id')->limit(5)])
            ->orderByDesc('id')->limit(50)->get();

        return ApiResponse::success(['runs' => $runs->map(fn (ContactSequenceRun $run) => [
            'id' => $run->uuid,
            'status' => $run->status,
            'stop_reason' => $run->stop_reason,
            'attempts' => $run->attempts,
            'missed' => $run->missed,
            'next_due_at' => $run->next_due_at?->toIso8601String(),
            'last_error' => $run->last_error,
            'lead' => ['id' => $run->lead?->uuid, 'name' => $run->lead?->full_name],
            'steps' => $run->steps->map(fn ($s) => ['kind' => $s->kind, 'attempt' => $s->attempt, 'result' => $s->result, 'detail' => $s->detail, 'at' => $s->created_at?->toIso8601String()])->values(),
        ])->values()]);
    }

    /** Try ONE failed run again, safely: it goes back to active and the next sweep carries it on. */
    public function retry(Request $request, string $uuid)
    {
        $this->authorize('create', AutomationRule::class);

        $run = ContactSequenceRun::query()->where('uuid', $uuid)
            ->whereHas('lead', fn ($q) => $q->visibleTo($request->user()))->with('lead')->firstOrFail();

        if (! $this->engine->retry($run)) {
            return ApiResponse::error('This run has nothing to retry.', null, 422);
        }

        return ApiResponse::success(['id' => $run->uuid, 'status' => ContactSequenceRun::ACTIVE]);
    }

    /** A placeholder nothing can fill is refused when the wording is saved, not silently dropped in front of a customer. */
    private function placeholdersOk(): \Closure
    {
        return function ($attribute, $value, $fail) {
            $unknown = SequenceMessage::unknownPlaceholders(is_string($value) ? $value : null);

            if ($unknown !== []) {
                $fail('Unknown placeholder: '.implode(', ', array_map(fn (string $key) => '{{'.$key.'}}', $unknown)));
            }
        };
    }

    private function project(?string $uuid): ?Project
    {
        return $uuid ? Project::query()->where('uuid', $uuid)->firstOrFail() : null;
    }

    /** @return array<string,mixed> */
    private function present(?ContactSequence $sequence, ?Project $project): array
    {
        $sequence ??= new ContactSequence(['gaps' => ContactSequence::DEFAULT_GAPS, 'is_enabled' => false, 'first_due_minutes' => 15, 'max_attempts' => 5, 'working_hours_only' => true, 'missed_grace_minutes' => 60, 'max_missed' => 2, 'version' => 0]);

        $preview = SequenceMessage::for($sequence, (new Lead)->forceFill(['full_name' => 'عميل تجريبي', 'phone_normalized' => '+966500000000', 'city' => 'الرياض']), 'اسم المندوب', 'اسم الشركة');

        return [
            'id' => $sequence->uuid,
            'project_id' => $project?->uuid,
            'is_enabled' => (bool) $sequence->is_enabled,
            'first_due_minutes' => (int) $sequence->first_due_minutes,
            'gaps' => array_values((array) $sequence->gaps),
            'max_attempts' => (int) $sequence->max_attempts,
            'working_hours_only' => (bool) $sequence->working_hours_only,
            'missed_grace_minutes' => (int) $sequence->missed_grace_minutes,
            'max_missed' => (int) $sequence->max_missed,
            'version' => (int) $sequence->version,
            'message_template' => $sequence->message_template,
            'opt_out_footer' => $sequence->opt_out_footer,
            // One entry per attempt up to the limit: the wording of its own, or null where the general wording applies.
            'step_messages' => collect(range(1, max(1, (int) $sequence->max_attempts)))->map(fn (int $n) => $sequence->messageForAttempt($n))->all(),
            // What a rep will be offered, with a made-up customer: sample wording, never a real person's.
            'preview' => ['text' => $preview['text'], 'footer' => $preview['footer'], 'sample' => true],
            'defaults' => ['message_template' => SequenceMessage::DEFAULT_TEMPLATE, 'opt_out_footer' => SequenceMessage::DEFAULT_FOOTER],
            'placeholders' => SequenceMessage::PLACEHOLDERS,
            'limits' => ['first_due' => [1, 10080], 'gap' => [5, 43200], 'gaps' => [1, 8], 'attempts' => [1, 15], 'template' => SequenceMessage::MAX_TEMPLATE, 'footer' => SequenceMessage::MAX_FOOTER],
        ];
    }
}
