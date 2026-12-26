<?php

namespace App\Domain\Automation;

use App\Models\AutomationRule;
use Illuminate\Support\Collection;

/**
 * Rules that can get in each other's way, read from the rules themselves and never from a guess about customers.
 *
 * Two live rules on the same trigger and the same project can both reach one lead. This names the ways that goes
 * wrong, each with the two rules and what they share, so a manager fixes the rules instead of finding out from a
 * customer who got two messages. Overlap is "possible": the conditions are compared by project and by identity,
 * not evaluated, so a pair is reported as `same_audience` (identical conditions) or `may_overlap` and says which.
 *
 * Kinds: `duplicate_message` (both write on the same channel), `competing_assign` (both choose an owner),
 * `competing_stage` (both move the stage, to different places) and `shadowed` (a rule that stops the rest runs first,
 * so the later one never runs on what the first one catches).
 */
class RuleConflicts
{
    public const MESSAGE_ACTIONS = ['send_whatsapp' => 'whatsapp', 'ask_qualification' => 'whatsapp', 'request_appointment' => 'whatsapp', 'start_nurture' => 'whatsapp', 'send_email' => 'email'];

    /** @return list<array{kind:string, audience:string, channel:?string, rules:list<array{id:string,name:string}>}> */
    public function all(): array
    {
        $rules = AutomationRule::query()->where('is_enabled', true)->orderBy('trigger')->orderBy('priority')->get();
        $found = [];

        foreach ($rules->groupBy('trigger') as $group) {
            $group = $group->values();

            foreach ($group as $i => $a) {
                foreach ($group->slice($i + 1) as $b) {
                    $audience = $this->audience($a, $b);

                    if ($audience === null) {
                        continue;
                    }

                    foreach ($this->between($a, $b) as [$kind, $channel]) {
                        $found[] = [
                            'kind' => $kind,
                            'audience' => $audience,
                            'channel' => $channel,
                            'rules' => [['id' => $a->uuid, 'name' => $a->name], ['id' => $b->uuid, 'name' => $b->name]],
                        ];
                    }
                }
            }
        }

        return $found;
    }

    /** The conflicts a given rule is part of, for the row that shows it. @return array<string, list<array>> keyed by rule uuid */
    public function byRule(): array
    {
        $by = [];

        foreach ($this->all() as $conflict) {
            foreach ($conflict['rules'] as $rule) {
                $other = collect($conflict['rules'])->firstWhere(fn ($r) => $r['id'] !== $rule['id']);
                $by[$rule['id']][] = ['kind' => $conflict['kind'], 'audience' => $conflict['audience'], 'channel' => $conflict['channel'], 'with' => $other];
            }
        }

        return $by;
    }

    /** 'same_audience', 'may_overlap', or null when the two can never meet (different projects, or an `all`/`any` mismatch is not judged). */
    private function audience(AutomationRule $a, AutomationRule $b): ?string
    {
        $pa = $this->project($a);
        $pb = $this->project($b);

        if ($pa !== null && $pb !== null && $pa !== $pb) {
            return null;
        }

        $same = $this->normal($a->conditions) === $this->normal($b->conditions) && ($a->condition_match ?? 'all') === ($b->condition_match ?? 'all');

        return $same ? 'same_audience' : 'may_overlap';
    }

    /** @return list<array{0:string,1:?string}> */
    private function between(AutomationRule $a, AutomationRule $b): array
    {
        $out = [];
        $ma = $this->channels($a);
        $mb = $this->channels($b);

        foreach (array_intersect($ma, $mb) as $channel) {
            // Two rules that wait for different times are a sequence, not a collision.
            if ($this->delays($a, $channel) === $this->delays($b, $channel)) {
                $out[] = ['duplicate_message', $channel];
            }
        }

        if ($this->has($a, 'assign') && $this->has($b, 'assign')) {
            $out[] = ['competing_assign', null];
        }

        $stagesA = $this->stages($a);
        $stagesB = $this->stages($b);

        if ($stagesA !== [] && $stagesB !== [] && $stagesA !== $stagesB) {
            $out[] = ['competing_stage', null];
        }

        // The earlier rule (lower priority number) stops the rest: the later one only runs on what the first did not catch.
        if ($a->stops_processing && $this->normal($b->conditions) === $this->normal($a->conditions)) {
            $out[] = ['shadowed', null];
        }

        return $out;
    }

    /** @return list<string> */
    private function channels(AutomationRule $rule): array
    {
        return collect($rule->actions ?? [])
            ->map(fn ($x) => self::MESSAGE_ACTIONS[$x['type'] ?? ''] ?? (($x['type'] ?? '') === 'share_file' && ($x['send'] ?? true) ? (($x['channel'] ?? 'whatsapp') === 'email' ? 'email' : 'whatsapp') : null))
            ->filter()->unique()->values()->all();
    }

    /** @return list<int> */
    private function delays(AutomationRule $rule, string $channel): array
    {
        return collect($rule->actions ?? [])
            ->filter(fn ($x) => (self::MESSAGE_ACTIONS[$x['type'] ?? ''] ?? null) === $channel)
            ->map(fn ($x) => (int) ($x['delay_minutes'] ?? 0))->sort()->values()->all();
    }

    private function has(AutomationRule $rule, string $type): bool
    {
        return collect($rule->actions ?? [])->contains(fn ($x) => ($x['type'] ?? null) === $type);
    }

    /** @return list<string> */
    private function stages(AutomationRule $rule): array
    {
        return collect($rule->actions ?? [])->where('type', 'change_stage')->pluck('status')->filter()->unique()->sort()->values()->all();
    }

    private function project(AutomationRule $rule): ?string
    {
        $value = collect($rule->conditions ?? [])->firstWhere('field', 'project_id')['value'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function normal(?array $conditions): string
    {
        /** @var Collection<int,array> $c */
        $c = collect($conditions ?? [])->map(fn ($x) => json_encode($x, JSON_UNESCAPED_UNICODE))->sort()->values();

        return $c->implode('|');
    }
}
