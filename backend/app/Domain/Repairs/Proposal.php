<?php

namespace App\Domain\Repairs;

/**
 * What one repair would do, shown before anything is written: the exact rows and the value each one has now and would
 * have after. A proposal that cannot be applied by a machine (it needs a person's decision) says so and carries no edits.
 */
final class Proposal
{
    /**
     * @param  list<array{table:string,id:int,field:string,before:?string,after:?string}>  $edits  the writes; empty for a note-only proposal
     * @param  array<string,mixed>  $extra  what the screen shows beside the edits (the record kept in a merge, how many rows move)
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $key,
        public readonly string $label,
        public readonly array $edits,
        public readonly bool $applicable = true,
        public readonly ?string $evidence = null,
        public readonly array $extra = [],
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'applicable' => $this->applicable,
            'evidence' => $this->evidence,
            'changes' => array_map(fn (array $e) => ['field' => $e['field'], 'before' => $e['before'] ?? null, 'after' => $e['after'] ?? null], $this->edits),
            'extra' => $this->extra,
        ];
    }
}
