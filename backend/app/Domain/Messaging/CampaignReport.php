<?php

namespace App\Domain\Messaging;

use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use Illuminate\Support\Facades\DB;

/**
 * What became of one campaign's own emails: the delivery steps, why the failed ones failed and whose move it is, and
 * where each group of people came from. Every query runs through the tenant scope, and the join to leads repeats the
 * tenant predicate, so another company's campaign id reads nothing.
 */
class CampaignReport
{
    /** @return array<string,mixed> */
    public function for(MessageCampaign $campaign, bool $workspaceHasOwnMail = false): array
    {
        $base = fn () => LeadMessage::query()->where('message_campaign_id', $campaign->id);

        $c = $base()->toBase()->selectRaw(implode(', ', [
            'count(*) as total',
            "count(*) filter (where status = 'pending') as pending",
            'count(*) filter (where sent_at is not null) as sent',
            "count(*) filter (where delivered_at is not null or status in ('delivered','read')) as delivered",
            "count(*) filter (where read_at is not null or status = 'read') as \"read\"",
            "count(*) filter (where status = 'failed') as failed",
            "count(*) filter (where status = 'failed' and failure_code = 'bounced') as bounced",
        ]))->first();

        $failures = $base()->where('status', 'failed')->toBase()
            ->selectRaw(FailureReasons::sqlCase(['failure_code', 'failure_reason']).' as reason, count(*) as total, max(failed_at) as last_at')
            ->groupBy('reason')->orderByDesc('total')->get()
            ->map(fn ($r) => [
                'group' => $r->reason, 'kind' => FailureReasons::kindOf($r->reason),
                'actor' => FailureReasons::actorOf($r->reason, $workspaceHasOwnMail), 'count' => (int) $r->total,
            ])->values()->all();

        // By where the person came from, in one grouped query. leads is joined on its own tenant too.
        $sources = DB::table('lead_messages as m')
            ->join('leads as l', fn ($j) => $j->on('l.id', '=', 'm.lead_id')->on('l.tenant_id', '=', 'm.tenant_id'))
            ->where('m.tenant_id', $campaign->tenant_id)->where('m.message_campaign_id', $campaign->id)
            ->selectRaw("coalesce(l.platform, 'other') as platform, count(*) as total, count(*) filter (where m.status = 'failed') as failed")
            ->groupBy('platform')->orderByDesc('total')->get()
            ->map(fn ($r) => ['platform' => $r->platform, 'count' => (int) $r->total, 'failed' => (int) $r->failed])->values()->all();

        $total = (int) $c->total;

        return [
            'total' => $total,
            'pending' => (int) $c->pending,
            'sent' => (int) $c->sent,
            // Mail gives no delivery receipt: only a bounce or an open says anything, so delivered is known only when something said it.
            'delivered' => (int) $c->delivered,
            'read' => (int) $c->read,
            'failed' => (int) $c->failed,
            'bounced' => (int) $c->bounced,
            'failures' => $failures,
            'sources' => $sources,
            // How many of the failed could be written to again, counted by the same rule the resend uses.
            'resendable' => in_array($campaign->status, ['done', 'failed'], true) ? app(CampaignAudience::class)->size(['resend_failed_of' => $campaign->uuid])['count'] : null,
        ];
    }
}
