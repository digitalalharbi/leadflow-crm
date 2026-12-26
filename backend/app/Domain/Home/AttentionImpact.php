<?php

namespace App\Domain\Home;

use App\Models\AttentionSnapshot;
use App\Support\WorkspaceDay;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Did the day move the row? The first count of each attention row in a workspace day is kept; the rest of the day is
 * read against it. Only for people who see the whole workspace: a rep's count is their own slice, and measuring that
 * against a workspace baseline would be a false comparison, so a rep gets no impact at all.
 *
 * `pending` while the baseline is fresh (under half an hour old) — too early to say, and saying "unchanged" then would be
 * a claim nobody has the data for. A row that appears for the first time today has no baseline before it and is
 * `pending` too. Rows that vanished (count 0) are not rows and are not reported here.
 */
class AttentionImpact
{
    private const TOO_EARLY_MINUTES = 30;

    /**
     * @param  Collection<int,array<string,mixed>>  $rows  Attention rows with `key` and `count`.
     * @return Collection<int,array<string,mixed>> The same rows with `impact` {before, after, status}.
     */
    public function attach(Collection $rows): Collection
    {
        $day = WorkspaceDay::start()->setTimezone(WorkspaceDay::zone())->toDateString();
        $known = AttentionSnapshot::query()->where('day', $day)->get()->keyBy('key');

        return $rows->map(function (array $row) use ($day, $known) {
            $base = $known->get($row['key']);

            if ($base === null) {
                try {
                    $base = AttentionSnapshot::query()->create(['day' => $day, 'key' => $row['key'], 'count' => $row['count'], 'seen_at' => now()]);
                } catch (UniqueConstraintViolationException) {
                    $base = AttentionSnapshot::query()->where('day', $day)->where('key', $row['key'])->first();
                }
            }

            $tooEarly = $base === null || $base->seen_at->diffInMinutes(now()) < self::TOO_EARLY_MINUTES;

            return $row + ['impact' => [
                'before' => $base?->count,
                'after' => $row['count'],
                'status' => match (true) {
                    $tooEarly => 'pending',
                    $row['count'] < $base->count => 'improved',
                    $row['count'] > $base->count => 'worse',
                    default => 'unchanged',
                },
            ]];
        });
    }
}
