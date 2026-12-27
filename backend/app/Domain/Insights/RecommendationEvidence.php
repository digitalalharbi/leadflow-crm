<?php

namespace App\Domain\Insights;

use App\Models\Anomaly;
use App\Models\RecommendedAction;
use Illuminate\Support\Str;

/**
 * Why a recommendation was made, from what the workspace already recorded and with no model and no amounts:
 * the finding it came from, the counts it saw, the period, and how sure the finding was (from the size of the
 * sample it stood on). A recommendation that did not come from a finding of this workspace says so with nulls;
 * another workspace's finding id matches nothing, because the lookup is tenant-scoped.
 */
class RecommendationEvidence
{
    /** @return array{source:?string, confidence:?string, period:?array<string,mixed>, evidence:?array<string,mixed>, link:?string}|null */
    public function for(RecommendedAction $a): ?array
    {
        if ($a->signal_kind !== 'anomaly' || ! is_string($a->signal_ref) || ! Str::isUuid($a->signal_ref)) {
            return null;
        }

        $finding = Anomaly::query()->where('uuid', $a->signal_ref)->first();
        $frame = (array) ($finding?->context['frame'] ?? []);

        if ($finding === null || $frame === []) {
            return null;
        }

        // Counts and names only: the finding's kind and the numbers it observed, never a spend figure.
        $evidence = (array) ($frame['evidence'] ?? []);

        if (in_array($finding->kind, ['cpl_spike', 'spend_no_qualified', 'manual_spend_stale'], true)) {
            $evidence = ['observed' => null, 'expected' => null, 'sample' => $evidence['sample'] ?? null];
        }

        return [
            'source' => $finding->kind,
            'confidence' => $frame['confidence'] ?? null,
            'period' => $frame['period'] ?? null,
            'evidence' => $evidence,
            'link' => $frame['link'] ?? null,
        ];
    }
}
