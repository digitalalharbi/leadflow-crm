<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Sanctum's token, minus one write per request.
 *
 * Sanctum stamps `last_used_at` on every authenticated call. A screen that opens with two dozen parallel calls was
 * therefore issuing two dozen UPDATEs against the same row, each waiting for the previous one's commit: the calls
 * queued behind a lock that guards nothing anybody reads at that precision (the device list shows "last used", the team
 * list the latest of them).
 *
 * Now the stamp is written at most once a minute, and by one conditional UPDATE — a call that arrives while another is
 * already writing finds the row fresh and writes nothing.
 */
class PersonalAccessToken extends SanctumToken
{
    /** Seconds a stamp stays good. */
    public const STAMP_SECONDS = 60;

    public function save(array $options = []): bool
    {
        if (! $this->exists || array_keys($this->getDirty()) !== ['last_used_at']) {
            return parent::save($options);
        }

        $stamp = $this->last_used_at;

        // Stamped within the minute already (as this request read it): no statement at all.
        if ($this->getOriginal('last_used_at') !== null && $this->getOriginal('last_used_at') > now()->subSeconds(self::STAMP_SECONDS)) {
            $this->syncOriginal();

            return true;
        }

        static::query()
            ->whereKey($this->getKey())
            ->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subSeconds(self::STAMP_SECONDS)))
            ->update(['last_used_at' => $stamp]);

        $this->syncOriginal();

        return true;
    }
}
