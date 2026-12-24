<?php

namespace App\Domain\Qualification;

use App\Domain\Leads\PipelineOverview;
use App\Domain\Leads\StageAnnouncer;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Enums\QualificationStatus;
use App\Models\CustomFieldValue;
use App\Models\Lead;
use App\Models\QualificationProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Leads\ActivityLogger;

/**
 * Qualification by the workspace's own rules, with no AI involved.
 *
 * Every criterion reads one fact the lead already holds and answers match, no_match or unknown. An unknown
 * is never turned into a yes or a no: a lead whose answer is missing stays "needs review". The verdict is
 * qualified, not_qualified (a required criterion plainly failed) or needs_review, and it carries the list
 * of criteria with what each found, so a person can see why.
 *
 * A person's decision (source "manual") is never touched, and neither is a status the answers already earned
 * (qualified or partially qualified without a rule behind it). Closed leads are left alone.
 *
 * The workspace is whatever the lead belongs to: the profile is read through the tenant scope, so a lead can
 * only ever be judged by its own workspace's rules.
 */
class QualificationEngine
{
    public const SOURCE_RULE = 'rule';

    public const SOURCE_MANUAL = 'manual';

    /** The vocabulary: key => default params. A new criterion is added here and in the screen. */
    public const CRITERIA = [
        'reached' => [],
        'replied' => [],
        'responded_within' => ['minutes' => 60],
        'budget' => ['min' => null],
        'form_answers' => ['min' => 2],
        'city' => ['values' => []],
        'source' => ['values' => []],
    ];

    /** The reasons a person may give for "not qualified". */
    public const REASONS = ['wrong_number', 'not_interested', 'outside_area', 'budget_mismatch', 'not_a_buyer', 'duplicate', 'other'];

    /** After how long without an answer a contacted lead counts as "did not reply". */
    private const REPLY_WAIT_HOURS = 24;

    /**
     * The workspace's own profile, or the default it would start from (off, never saved by reading). With a project, that
     * project's own profile when it has one, otherwise the workspace's.
     */
    public function profileFor(?Tenant $tenant = null, ?int $projectId = null): QualificationProfile
    {
        $profile = null;

        if ($projectId !== null) {
            $profile = QualificationProfile::query()->where('project_id', $projectId)->first();
        }

        $profile ??= QualificationProfile::query()->whereNull('project_id')->first();

        if ($profile === null) {
            $profile = new QualificationProfile(['is_enabled' => false, 'criteria' => [], 'min_matches' => 2, 'version' => 0]);
        }

        $profile->criteria = $this->normalise($profile->criteria ?? []);

        return $profile;
    }

    /** The profile that judges this lead: its project's own, or the workspace's. */
    public function profileForLead(Lead $lead): QualificationProfile
    {
        return $this->profileFor(null, $lead->project_id);
    }

    /** Stored criteria merged over the defaults, so a criterion added later shows up switched off. */
    public function normalise(array $stored): array
    {
        $on = ['reached', 'replied', 'budget', 'form_answers'];
        $out = [];

        foreach (self::CRITERIA as $key => $params) {
            $row = $stored[$key] ?? [];
            $out[$key] = [
                'enabled' => (bool) ($row['enabled'] ?? in_array($key, $on, true)),
                'mode' => ($row['mode'] ?? 'optional') === 'required' ? 'required' : 'optional',
                'params' => array_replace($params, array_intersect_key((array) ($row['params'] ?? []), $params)),
            ];
        }

        return $out;
    }

    /** @return array{status: QualificationStatus, reason: ?string, criteria: list<array<string,mixed>>, matched: int, required: int, version: int, confidence: int} */
    public function evaluate(Lead $lead, ?QualificationProfile $profile = null): array
    {
        $profile ??= $this->profileForLead($lead);
        $rows = [];

        foreach ($profile->criteria as $key => $config) {
            if (! $config['enabled']) {
                continue;
            }

            [$state, $detail] = $this->check($lead, $key, $config['params']);
            $rows[] = ['key' => $key, 'mode' => $config['mode'], 'state' => $state, 'detail' => $detail];
        }

        $required = array_values(array_filter($rows, fn ($r) => $r['mode'] === 'required'));
        $optional = array_values(array_filter($rows, fn ($r) => $r['mode'] === 'optional'));
        $failed = collect($required)->firstWhere('state', 'no_match');
        $optionalMatched = count(array_filter($optional, fn ($r) => $r['state'] === 'match'));
        $needed = min((int) $profile->min_matches, count($optional));

        $status = match (true) {
            $rows === [] => QualificationStatus::NeedsReview,
            $failed !== null => QualificationStatus::NotQualified,
            collect($required)->every(fn ($r) => $r['state'] === 'match') && $optionalMatched >= $needed && ($required !== [] || $needed > 0) => QualificationStatus::Qualified,
            default => QualificationStatus::NeedsReview,
        };

        return [
            'status' => $status,
            'reason' => $status === QualificationStatus::NotQualified ? 'rule_'.$failed['key'] : null,
            'criteria' => $rows,
            'matched' => count(array_filter($rows, fn ($r) => $r['state'] === 'match')),
            'required' => count($required),
            'version' => (int) $profile->version,
            // How much of what the rules ask was actually known. Not a probability: 3 known of 4 asked is 75.
            'confidence' => $rows === [] ? 0 : (int) round(100 * count(array_filter($rows, fn ($r) => $r['state'] !== 'unknown')) / count($rows)),
        ];
    }

    /** Whether the engine may judge this lead at all, and why not. */
    public function eligible(Lead $lead): bool
    {
        if ($lead->qualification_source === self::SOURCE_MANUAL) {
            return false;
        }

        if (in_array($lead->status, [LeadStatus::Won, LeadStatus::Lost, LeadStatus::Invalid, LeadStatus::NoResponse], true)) {
            return false;
        }

        // What the answers already earned is kept: a rule only speaks for leads nobody has judged.
        $current = $lead->qualification_status;

        return $lead->qualification_source === self::SOURCE_RULE
            || $current === null
            || in_array($current, [QualificationStatus::Unqualified, QualificationStatus::NeedsReview], true);
    }

    /**
     * The verdict as attributes on the lead, not yet saved. Used by the places that already save the lead
     * after scoring it (ingestion, the qualification form), so one decision is written once.
     */
    public function fill(Lead $lead): ?QualificationStatus
    {
        $profile = $this->profileForLead($lead);

        if (! $profile->is_enabled || ! $this->eligible($lead)) {
            return null;
        }

        $verdict = $this->evaluate($lead, $profile);
        $this->write($lead, $verdict);

        return $verdict['status'];
    }

    /**
     * Judges and saves one lead. Idempotent: the same facts give the same verdict and nothing is written
     * (and no timeline row added) when it is the one the lead already carries.
     *
     * @return array{changed: bool, status: ?QualificationStatus, verdict: ?array<string,mixed>}
     */
    public function apply(Lead $lead, bool $dryRun = false, bool $requireEnabled = true, ?QualificationProfile $profile = null, bool $announce = true): array
    {
        $profile ??= $this->profileForLead($lead);

        if (($requireEnabled && ! $profile->is_enabled) || ! $this->eligible($lead)) {
            return ['changed' => false, 'status' => null, 'verdict' => null];
        }

        $verdict = $this->evaluate($lead, $profile);
        $same = $lead->qualification_status === $verdict['status']
            && $lead->qualification_source === self::SOURCE_RULE
            && ($lead->qualification_explain['criteria'] ?? null) === $verdict['criteria']
            && (int) $lead->qualification_rule_version === $verdict['version'];

        if ($same) {
            return ['changed' => false, 'status' => $verdict['status'], 'verdict' => $verdict];
        }

        $statusChanged = $lead->qualification_status !== $verdict['status'];
        $before = $lead->qualification_status?->value;

        if (! $dryRun) {
            $this->write($lead, $verdict);
            $lead->saveQuietly();

            // The same hand-off and platform feedback a lead qualified by its answers gets. A backfill stays quiet.
            if ($announce) {
                app(StageAnnouncer::class)->qualifiedByAnswers($lead, $before, null);
            }

            if ($statusChanged) {
                app(ActivityLogger::class)->log($lead, ActivityType::QualificationUpdated, null, null, [
                    'decision' => $verdict['status']->value,
                    'source' => self::SOURCE_RULE,
                    'reason' => $verdict['reason'],
                ]);
            }
        }

        return ['changed' => $statusChanged, 'status' => $verdict['status'], 'verdict' => $verdict];
    }

    /**
     * Every eligible lead of the current workspace, in chunks. Dry run by default at the call sites; the
     * counts say what a run would do, by verdict.
     *
     * @return array{scanned: int, changed: int, skipped: int, by_status: array<string,int>, samples: list<array<string,mixed>>}
     */
    public function backfill(bool $dryRun = true, ?int $limit = null): array
    {
        $profiles = [];
        $out = ['scanned' => 0, 'changed' => 0, 'skipped' => 0, 'by_status' => [], 'samples' => []];

        $query = Lead::query()->whereRaw(PipelineOverview::openSql())->where(fn ($q) => $q
            ->whereNull('qualification_source')->orWhere('qualification_source', self::SOURCE_RULE)
            ->orWhere('qualification_status', QualificationStatus::Unqualified->value));

        $query->orderBy('id')->chunkById(200, function ($leads) use (&$out, &$profiles, $dryRun, $limit) {
            foreach ($leads as $lead) {
                if ($limit !== null && $out['scanned'] >= $limit) {
                    return false;
                }

                $out['scanned']++;
                // One profile lookup per project, however many leads it has.
                $profile = $profiles[$lead->project_id ?? 0] ??= $this->profileForLead($lead);
                $result = $this->apply($lead, $dryRun, false, $profile, false);

                if ($result['verdict'] === null) {
                    $out['skipped']++;

                    continue;
                }

                $key = $result['status']->value;
                $out['by_status'][$key] = ($out['by_status'][$key] ?? 0) + 1;
                $out['changed'] += $result['changed'] ? 1 : 0;

                if ($result['changed'] && count($out['samples']) < 5) {
                    $out['samples'][] = ['uuid' => $lead->uuid, 'status' => $key, 'criteria' => $result['verdict']['criteria']];
                }
            }

            return true;
        });

        return $out;
    }

    /**
     * The whole contact sequence ran and nobody answered. Only where the workspace's rules are on (a workspace that
     * never assessed its leads keeps them "not assessed"), never over a person's decision, and never over a lead the
     * rules already called qualified: an unanswered phone does not undo what the answers earned. It is a fact about
     * contact, so it lifts the moment the customer replies and the rules judge the lead again.
     */
    public function markUnreachable(Lead $lead, int $attempts): bool
    {
        $profile = $this->profileForLead($lead);

        if (! $profile->is_enabled || ! $this->eligible($lead) || $lead->qualification_status === QualificationStatus::Qualified) {
            return false;
        }

        if ($lead->qualification_status === QualificationStatus::Unreachable) {
            return false;
        }

        $before = $lead->qualification_status?->value;

        $lead->qualification_status = QualificationStatus::Unreachable;
        $lead->qualification_source = self::SOURCE_RULE;
        $lead->qualification_reason = 'no_answer';
        $lead->qualification_note = null;
        $lead->qualification_explain = ['criteria' => [], 'attempts' => $attempts];
        $lead->qualification_rule_version = (int) $profile->version;
        $lead->qualification_confidence = 100;
        $lead->qualification_decided_at = now();
        $lead->qualification_decided_by = null;
        $lead->saveQuietly();

        app(ActivityLogger::class)->log($lead, ActivityType::QualificationUpdated, null, null, [
            'decision' => QualificationStatus::Unreachable->value,
            'source' => self::SOURCE_RULE,
            'reason' => 'no_answer',
            'attempts' => $attempts,
            'from' => $before,
        ]);

        return true;
    }

    /** A person's decision. Never overwritten by a rule afterwards. */
    public function decide(Lead $lead, QualificationStatus $decision, User $actor, ?string $reason = null, ?string $note = null): bool
    {
        $changed = $lead->qualification_status !== $decision || $lead->qualification_source !== self::SOURCE_MANUAL;
        $before = $lead->qualification_status?->value;

        $lead->forceFill([
            'qualification_status' => $decision,
            'qualification_source' => self::SOURCE_MANUAL,
            'qualification_reason' => $decision === QualificationStatus::NotQualified ? $reason : null,
            'qualification_note' => $decision === QualificationStatus::NotQualified ? ($note !== null ? mb_substr($note, 0, 255) : null) : null,
            'qualification_explain' => null,
            'qualification_rule_version' => null,
            'qualification_confidence' => null,
            'qualification_decided_at' => now(),
            'qualification_decided_by' => $actor->id,
        ]);

        if ($decision === QualificationStatus::Qualified && $lead->qualified_at === null) {
            $lead->qualified_at = now();
        }

        $lead->save();

        app(StageAnnouncer::class)->qualifiedByAnswers($lead, $before, $actor);

        return $changed;
    }

    private function write(Lead $lead, array $verdict): void
    {
        $lead->qualification_status = $verdict['status'];
        $lead->qualification_source = self::SOURCE_RULE;
        $lead->qualification_reason = $verdict['reason'];
        $lead->qualification_note = null;
        $lead->qualification_explain = ['criteria' => $verdict['criteria']];
        $lead->qualification_rule_version = $verdict['version'];
        $lead->qualification_confidence = $verdict['confidence'];
        $lead->qualification_decided_at = now();
        $lead->qualification_decided_by = null;

        if ($verdict['status'] === QualificationStatus::Qualified && $lead->qualified_at === null) {
            $lead->qualified_at = now();
        }
    }

    /** @return array{0: string, 1: ?string} state and the value that decided it */
    private function check(Lead $lead, string $key, array $params): array
    {
        return match ($key) {
            'reached' => $lead->first_contact_at !== null ? ['match', null] : ['unknown', null],
            'replied' => match (true) {
                $lead->first_response_at !== null => ['match', null],
                $lead->first_contact_at !== null && $lead->first_contact_at->lt(now()->subHours(self::REPLY_WAIT_HOURS)) => ['no_match', null],
                default => ['unknown', null],
            },
            'responded_within' => $this->respondedWithin($lead, max(1, (int) ($params['minutes'] ?? 60))),
            'budget' => $this->budget($lead, $params['min'] ?? null),
            'form_answers' => $this->answers($lead, max(1, (int) ($params['min'] ?? 2))),
            'city' => $this->inList($lead->city, (array) ($params['values'] ?? [])),
            'source' => $this->inList($lead->platform instanceof \BackedEnum ? $lead->platform->value : ($lead->platform ?: $lead->source), (array) ($params['values'] ?? []), $lead->source),
            default => ['unknown', null],
        };
    }

    private function respondedWithin(Lead $lead, int $minutes): array
    {
        if ($lead->first_contact_at === null) {
            return ['unknown', null];
        }

        if ($lead->first_response_at !== null) {
            $took = max(0, (int) $lead->first_contact_at->diffInMinutes($lead->first_response_at, true));

            return [$took <= $minutes ? 'match' : 'no_match', (string) $took];
        }

        return $lead->first_contact_at->copy()->addMinutes($minutes)->isPast() ? ['no_match', null] : ['unknown', null];
    }

    private function budget(Lead $lead, mixed $min): array
    {
        $value = $lead->budget_max ?? $lead->budget_min;

        if ($value === null) {
            return ['unknown', null];
        }

        if ($min === null || $min === '') {
            return ['match', (string) (float) $value];
        }

        return [(float) $value >= (float) $min ? 'match' : 'no_match', (string) (float) $value];
    }

    private function answers(Lead $lead, int $min): array
    {
        $filled = fn ($v) => filled($v) && $v !== 'unknown';
        $typed = collect([$lead->purchase_purpose, $lead->payment_method, $lead->financing_status, $lead->preferred_property_type, $lead->preferred_location, $lead->purchase_timeline, $lead->budget_max ?? $lead->budget_min])
            ->filter($filled)->count();
        $custom = CustomFieldValue::query()->where('lead_id', $lead->id)->whereNotNull('value')->where('value', '!=', '')->count();
        $count = $typed + $custom;

        return [$count >= $min ? 'match' : 'unknown', (string) $count];
    }

    /** @param list<string> $values */
    private function inList(?string $value, array $values, ?string $alt = null): array
    {
        $norm = fn ($v) => mb_strtolower(trim((string) $v));
        $values = array_values(array_filter(array_map($norm, $values), fn ($v) => $v !== ''));
        $candidates = array_values(array_filter([$norm($value), $alt !== null ? $norm($alt) : ''], fn ($v) => $v !== ''));

        if ($candidates === []) {
            return ['unknown', null];
        }

        if ($values === []) {
            return ['match', $candidates[0]];
        }

        return [array_intersect($candidates, $values) !== [] ? 'match' : 'no_match', $candidates[0]];
    }
}
