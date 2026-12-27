<?php

namespace App\Domain\Leads;

use App\Models\FileShare;
use App\Models\LeadMessage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The leads behind the dashboard journey's «وصلنا لهم»: a customer we wrote to, or sent a file to, since the window began.
 * One definition for the count (JourneyController) and for the list it opens (`/leads?reached_from=`), so the two cannot differ.
 */
final class JourneyWindow
{
    public static function reached(Builder $leads, CarbonInterface $since): Builder
    {
        return $leads->where(function (Builder $q) use ($since) {
            $q->whereExists(LeadMessage::query()->select('lead_messages.id')->whereColumn('lead_messages.lead_id', 'leads.id')->where('direction', 'outbound')->where('lead_messages.created_at', '>=', $since))
                ->orWhereExists(FileShare::query()->select('file_shares.id')->whereColumn('file_shares.lead_id', 'leads.id')->where('file_shares.created_at', '>=', $since));
        });
    }

    public static function arrived(Builder $leads, CarbonInterface $since): Builder
    {
        return $leads->where('leads.created_at', '>=', $since);
    }
}
