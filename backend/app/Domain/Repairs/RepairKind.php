<?php

namespace App\Domain\Repairs;

use App\Models\DataRepair;
use App\Models\User;

/**
 * One family of historical problem: how it is found, what fixing it would write, how it is written and how it is put back.
 *
 * Detection and preview write nothing. Everything runs inside the tenant context of the request, so a kind can only
 * ever see its own workspace's rows.
 */
abstract class RepairKind
{
    abstract public function key(): string;

    /**
     * One batch of the workspace's rows after a cursor, as the proposals they produce. The cursor keeps a page light on
     * a small server: nothing is loaded that the person has not asked to see.
     *
     * @return array{items:list<Proposal>,next:?string}
     */
    abstract public function scan(?string $cursor, int $limit): array;

    /** The proposal for one subject right now, or null when there is nothing (left) to repair. */
    abstract public function find(string $key): ?Proposal;

    /**
     * Writes the proposal. Returns what undo needs, or null when the row moved on since the preview (nothing is written).
     *
     * @return array{edits:list<array>,moved?:array,notes?:array}|null
     */
    public function apply(Proposal $proposal, User $by): ?array
    {
        $written = Edits::write($proposal->edits, (int) $by->tenant_id);

        return $written['applied'] === [] ? null : ['edits' => $written['applied']];
    }

    /**
     * Puts the previous values back.
     *
     * @return array{restored:int,conflicts:int,notes?:array}
     */
    public function undo(DataRepair $repair): array
    {
        return Edits::revert((array) $repair->edits, (int) $repair->tenant_id);
    }

    /** Anything the kind wants shown on its card besides the proposals. @return array<string,mixed> */
    public function meta(?User $viewer): array
    {
        return [];
    }
}
