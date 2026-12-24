<?php

namespace App\Domain\Attribution;

use App\Models\Lead;
use App\Models\LeadAttribution;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the history of where a lead came from.
 *
 * A new version is written only when the answer changed (status, basis, reason, credited touch or window); the old one is
 * closed and kept. Nothing here edits a past answer, and nothing turns an unattributed lead into a verified one except new
 * evidence the resolver can see.
 */
class AttributionLedger
{
    public function __construct(private AttributionResolver $resolver) {}

    /** The answer for a lead now: unchanged if nothing moved, a new version if something did. */
    public function refresh(Lead $lead, string $by = 'system', ?string $runId = null, ?int $windowDays = null): LeadAttribution
    {
        return $this->store($lead, $this->resolver->resolve($lead, $windowDays), $by, $runId);
    }

    /** Never allowed to cost the lead. */
    public function refreshSafely(Lead $lead): ?LeadAttribution
    {
        try {
            return DB::transaction(fn () => $this->refresh($lead));
        } catch (\Throwable $e) {
            Log::warning('lead_attribution_failed', ['error' => class_basename($e)]);

            return null;
        }
    }

    /** @param array<string,mixed> $answer */
    public function store(Lead $lead, array $answer, string $by, ?string $runId): LeadAttribution
    {
        $current = LeadAttribution::query()->where('lead_id', $lead->id)->where('is_current', true)->first();

        if ($current !== null && $this->same($current, $answer)) {
            return $current;
        }

        $attributes = [
            'lead_id' => $lead->id, 'project_id' => $lead->project_id,
            'version' => ($current?->version ?? 0) + 1, 'is_current' => true,
            'status' => $answer['status'], 'basis' => $answer['basis'], 'reason' => $answer['reason'],
            'window_days' => $answer['window_days'], 'touch_count' => $answer['touch_count'],
            'first_touch' => $answer['first_touch'], 'credited_touch' => $answer['credited_touch'],
            'channel' => $answer['channel'], 'campaign_key' => $answer['campaign_key'] !== null ? mb_substr((string) $answer['campaign_key'], 0, 191) : null,
            'computed_by' => $by, 'run_id' => $runId, 'computed_at' => now(),
        ];

        try {
            return DB::transaction(function () use ($current, $attributes) {
                $current?->forceFill(['is_current' => false, 'superseded_at' => now()])->save();

                return LeadAttribution::create($attributes);
            });
        } catch (QueryException $e) {
            // Two writers raced: the other one's answer is current, and this one's is the same question asked twice.
            if (($e->errorInfo[0] ?? null) === '23505') {
                return LeadAttribution::query()->where('lead_id', $lead->id)->where('is_current', true)->firstOrFail();
            }

            throw $e;
        }
    }

    /** What would change for a lead, without writing: the preview a backfill shows. @return array<string,mixed> */
    public function preview(Lead $lead, ?int $windowDays = null): array
    {
        $answer = $this->resolver->resolve($lead, $windowDays);
        $current = LeadAttribution::query()->where('lead_id', $lead->id)->where('is_current', true)->first();

        return [
            'before' => $current ? ['status' => $current->status, 'basis' => $current->basis, 'reason' => $current->reason] : null,
            'after' => ['status' => $answer['status'], 'basis' => $answer['basis'], 'reason' => $answer['reason']],
            'changes' => $current === null || ! $this->same($current, $answer),
        ];
    }

    /** Undo one backfill run: its versions go, and what each replaced is current again. @return int versions removed */
    public function rollback(string $runId): int
    {
        return DB::transaction(function () use ($runId) {
            $rows = LeadAttribution::query()->where('run_id', $runId)->get();

            foreach ($rows as $row) {
                $row->delete();
                LeadAttribution::query()->where('lead_id', $row->lead_id)->where('version', $row->version - 1)
                    ->update(['is_current' => true, 'superseded_at' => null]);
            }

            return $rows->count();
        });
    }

    /** @param array<string,mixed> $answer */
    private function same(LeadAttribution $row, array $answer): bool
    {
        $credited = fn (?array $t) => $t === null ? null : [$t['kind'] ?? null, $t['level'] ?? null, $t['intake_event_id'] ?? null, $t['tracking_link_id'] ?? null, $t['at'] ?? null];

        return $row->status === $answer['status'] && $row->basis === $answer['basis'] && $row->reason === $answer['reason']
            && $row->window_days === $answer['window_days'] && $row->touch_count === $answer['touch_count']
            && $credited($row->credited_touch) === $credited($answer['credited_touch'])
            && $credited($row->first_touch) === $credited($answer['first_touch']);
    }
}
