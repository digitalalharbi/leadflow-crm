<?php

namespace App\Domain\RealEstate;

use Illuminate\Validation\ValidationException;

/** The booking collides with another visit; carries what it collides with so a screen can show it. */
class VisitConflict extends ValidationException
{
    /** @param array<int, array{kind:string, appointment_id:?string, at:?string}> $conflicts */
    public static function because(array $conflicts): self
    {
        $e = self::withMessages(['scheduled_at' => ['visit_conflict']]);
        $e->conflicts = $conflicts;

        return $e;
    }

    /** @var array<int, array{kind:string, appointment_id:?string, at:?string}> */
    public array $conflicts = [];
}
