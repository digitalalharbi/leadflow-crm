<?php

namespace App\Enums;

/**
 * Deliberately separate from the pipeline stage. "Qualified" as a stage is a
 * decision the rep makes about where the lead sits in the funnel; this is about
 * how much we actually know about them. A lead can be contacted and still
 * unqualified, and a qualified lead can be lost.
 */
enum QualificationStatus: string
{
    case Unqualified = 'unqualified';
    case PartiallyQualified = 'partially_qualified';
    case Qualified = 'qualified';
    /** A person, or a rule, decided this lead is not a buyer. Always carries a reason. */
    case NotQualified = 'not_qualified';
    /** The rules could not decide: something they need is unknown. Never guessed. */
    case NeedsReview = 'needs_review';
    /** Tried the whole sequence and never got an answer. A fact about contact, not a verdict on the person; it lifts when they reply. */
    case Unreachable = 'unreachable';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
