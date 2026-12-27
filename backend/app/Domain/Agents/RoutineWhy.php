<?php

namespace App\Domain\Agents;

/**
 * The plain "why" line every routine run leaves in its thread: the reason, the counts behind it, how sure it is.
 *
 * Rules, not a model: it is written from the numbers the routine just counted in the workspace itself, so it runs for
 * every routine, including the ones {@see RoutineModelPolicy} holds back. It carries counts of customers, campaigns and
 * findings only, never an amount of spend, budget or revenue, and never a name, phone or message.
 */
final class RoutineWhy
{
    /**
     * @param  array<string,int>  $evidence  label => count, whole numbers only
     * @return array{routine:string,reason:string,evidence:array<string,int>,sample:int,confidence:string,link:?string,uses_ai:false}
     */
    public static function make(string $routine, string $reason, array $evidence, int $sample, ?string $link = null): array
    {
        return [
            'routine' => $routine,
            'reason' => $reason,
            'evidence' => array_map('intval', $evidence),
            'sample' => $sample,
            'confidence' => self::confidence($sample),
            'link' => $link,
            'uses_ai' => false,
        ];
    }

    public static function confidence(int $sample): string
    {
        return match (true) {
            $sample >= 50 => 'high',
            $sample >= 15 => 'medium',
            default => 'low',
        };
    }
}
