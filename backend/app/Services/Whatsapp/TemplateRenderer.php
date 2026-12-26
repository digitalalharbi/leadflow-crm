<?php

namespace App\Services\Whatsapp;

use App\Domain\Qualification\ProjectQualification;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\LeadAnswer;
use App\Models\User;

/**
 * Fills {{name}}, {{agent}}, {{company}} and {{project}} in a saved message.
 *
 * The rule that matters: a placeholder we cannot fill is removed, never sent.
 * A customer receiving "بخصوص اهتمامك بمشروع {{project}}" is worse than one
 * receiving a shorter sentence — it tells them a machine sent it and nobody
 * read it first.
 */
class TemplateRenderer
{
    /**
     * What each placeholder resolves to for this lead, or null where nothing
     * honest can be said.
     *
     * Exposed because a Meta template is not rendered by us at all — Meta
     * substitutes the variables itself, and refuses any that are empty. The
     * caller needs the raw values to decide whether the template can be sent
     * rather than a sentence with the gaps already closed up.
     *
     * @return array<string,?string>
     */
    public function values(Lead $lead, ?User $agent = null, ?string $company = null, array $extra = []): array
    {
        return $extra + [
            // A lead that arrived as a bare phone number has no first name, and
            // greeting someone by their own phone number is worse than not
            // greeting them — so an unusable name is dropped like any other
            // placeholder we cannot fill.
            'name' => $lead->first_name ?: $this->givenName($lead->full_name),
            // An automated message has no person sending it, so it is signed by the one who owns the lead: the customer
            // is told who will call, not left with "معك … من الشركة" and an empty signature.
            'agent' => ($agent ?? $lead->assignee)?->name,
            'company' => $company ?: $lead->tenant?->branding?->company_name ?: $lead->tenant?->name,
            'project' => $lead->project?->name,
            'city' => $lead->city,
            'price' => (float) $lead->project?->starting_price > 0 ? number_format((float) $lead->project->starting_price) : null,
            'questions' => $this->questions($lead),
            'facts' => $this->facts($lead),
            'appointment_time' => $this->appointmentTime($lead),
        ];
    }

    /**
     * The last mile: whatever is still braced in a text that is about to leave is removed, whoever wrote it and
     * whichever path carried it (a rule, a sequence, an inbox reply, a rep's edit). `render` already does this for
     * saved messages; the senders call this on the final text so no path can reach a customer with `{{...}}` in it.
     */
    public static function scrub(string $text): string
    {
        if (! str_contains($text, '{{')) {
            return $text;
        }

        $clean = preg_replace('/\{\{[^}\n]*\}\}?|\{\{/u', '', $text) ?? $text;
        $clean = preg_replace('/[ \t]+/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+([،,.؟!])/u', '$1', $clean) ?? $clean;

        return trim($clean);
    }

    /** The next booked visit, in words a customer reads at a glance; null when there is none, never a guess. */
    private function appointmentTime(Lead $lead): ?string
    {
        $next = Appointment::query()->withoutGlobalScopes()->where('lead_id', $lead->id)->upcoming()->orderBy('scheduled_at')->first();

        if ($next === null || $next->scheduled_at === null) {
            return null;
        }

        $at = $next->scheduled_at->copy()->timezone((string) config('app.timezone'));

        return $at->format('Y/m/d').' الساعة '.$at->format('g:i').' '.($at->format('A') === 'AM' ? 'صباحًا' : 'مساءً');
    }

    /**
     * What a customer wants to know first about the project, as short lines: where it is and what it starts at.
     * Only what the workspace has actually entered; with nothing to say the whole block is dropped, so a message
     * never carries a heading with nothing under it.
     */
    private function facts(Lead $lead): ?string
    {
        $project = $lead->project;
        $lines = [];

        if (filled($project?->location)) {
            $lines[] = 'الموقع: '.$project->location;
        }

        if ($project?->starting_price !== null && (float) $project->starting_price > 0) {
            $currency = (string) ($lead->tenant?->settings?->currency ?? 'SAR');
            $lines[] = 'يبدأ السعر من '.number_format((float) $project->starting_price, 0, '.', ',').' '.($currency === 'SAR' ? 'ريال' : $currency);
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    public function render(string $template, Lead $lead, ?User $agent = null, ?string $company = null, array $extra = []): string
    {
        $values = $this->values($lead, $agent, $company, $extra);

        // {{name|fallback}}: the writer's own safe words for a value we may not have. Resolved first, so what is left
        // below is only ever a bare placeholder.
        $rendered = preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\|([^{}]*)\}\}/iu',
            fn (array $m) => filled($values[strtolower($m[1])] ?? null) ? (string) $values[strtolower($m[1])] : trim($m[2]),
            $template,
        ) ?? $template;

        foreach ($values as $key => $value) {
            $rendered = filled($value)
                ? (preg_replace_callback('/\{\{\s*'.$key.'\s*\}\}/', fn () => (string) $value, $rendered) ?? $rendered)
                : $this->dropPlaceholder($rendered, $key);
        }

        // Anything we do not know about is dropped too, for the same reason.
        $rendered = preg_replace('/\{\{\s*[a-z_]+\s*\}\}/i', '', $rendered) ?? $rendered;

        // And whatever else is still braced — {{1}}, a typo, a half-written fallback — is never a customer's to read.
        $rendered = preg_replace('/\{\{[^}\n]*\}\}?|\{\{/u', '', $rendered) ?? $rendered;

        return $this->tidy($rendered);
    }

    /**
     * The placeholders a text uses that nothing honest can fill for this lead, and that carry no fallback of their own.
     * Exactly the ones `render` will drop, so a preview can say so before anything is sent.
     *
     * @return list<string>
     */
    public function dropped(string $template, Lead $lead, ?User $agent = null, ?string $company = null): array
    {
        $values = $this->values($lead, $agent, $company);
        $out = [];

        preg_match_all('/\{\{\s*([a-z_]+)\s*(\|[^{}]*)?\}\}/iu', $template, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $key = strtolower($match[1]);
            $fallback = isset($match[2]) ? trim(substr($match[2], 1)) : '';

            if (! filled($values[$key] ?? null) && $fallback === '') {
                $out[$key] = $key;
            }
        }

        return array_values($out);
    }

    /**
     * The first word of a full name, or nothing if it is not a name at all.
     *
     * "مرحبًا عبدالله" reads as a person; "مرحبًا عبدالله الكريم المحترم" reads
     * as a form letter, and "مرحبًا 0557778888" reads as a machine.
     */
    private function givenName(?string $fullName): ?string
    {
        $trimmed = trim((string) $fullName);

        if ($trimmed === '') {
            return null;
        }

        $first = preg_split('/\s+/u', $trimmed, 2)[0] ?? '';

        // Digits, punctuation or an email landed in the name column during
        // ingestion. None of those belong in a greeting.
        return preg_match('/^\p{L}/u', $first) === 1 ? $first : null;
    }

    /**
     * Remove the placeholder along with the preposition that introduces it, so
     * "بخصوص اهتمامك بمشروع {{project}}" does not become a dangling "بمشروع".
     */
    private function dropPlaceholder(string $text, string $key): string
    {
        $patterns = [
            '/\s*(?:بخصوص|بمشروع|في مشروع|لمشروع|من)?\s*\{\{\s*'.$key.'\s*\}\}/u',
            '/\{\{\s*'.$key.'\s*\}\}/u',
        ];

        foreach ($patterns as $pattern) {
            $replaced = preg_replace($pattern, '', $text);
            if ($replaced !== null && $replaced !== $text) {
                return $replaced;
            }
        }

        return $text;
    }

    /** Collapse the whitespace and stray punctuation a removal leaves behind. */
    private function tidy(string $text): string
    {
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+([،,.؟!])/u', '$1', $text) ?? $text;
        $text = preg_replace('/([،,])\s*([.؟!])/u', '$2', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * The project's questions this lead has not answered, numbered.
     *
     * Null when there are none, so a qualification message is never sent with
     * an empty list where the questions should be.
     */
    private function questions(Lead $lead): ?string
    {
        $answered = LeadAnswer::where('lead_id', $lead->id)->pluck('project_question_id')->all();

        $questions = app(ProjectQualification::class)
            ->questionsFor($lead)
            ->reject(fn ($question) => in_array($question->id, $answered, true))
            ->values();

        if ($questions->isEmpty()) {
            return null;
        }

        return $questions->map(fn ($question, $index) => ($index + 1).'. '.$question->label)->implode("\n");
    }
}
