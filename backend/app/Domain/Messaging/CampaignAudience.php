<?php

namespace App\Domain\Messaging;

use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who a bulk email may reach: leads of this company with an address that did not opt out, did not bounce and is
 * not a re-imported old enquiry, narrowed by status, project and source. The tenant scope applies to every query.
 */
class CampaignAudience
{
    public const MAX = 2000;

    /** Set at approval: the company and project the approver was looking at, replayed when the queued run starts. */
    public const SCOPE_KEY = '_scope';

    public function query(array $filters): Builder
    {
        $q = Lead::query()
            ->whereNotNull('email')->where('email', '<>', '')
            ->whereNull('email_opt_out_at')
            ->whereNull('email_bounced_at')
            ->whereNull('history_imported_at');

        if (! empty($filters['statuses'])) {
            $q->whereIn('status', (array) $filters['statuses']);
        }

        if (! empty($filters['platforms'])) {
            $q->whereIn('platform', (array) $filters['platforms']);
        }

        if (! empty($filters['project_uuids'])) {
            $q->whereIn('project_id', Project::query()->whereIn('uuid', (array) $filters['project_uuids'])->select('id'));
        }

        // A resend: only the people whose email in that campaign failed, and who still can be emailed (the lines above),
        // and who did not get through since, in it or in an earlier resend of it. The source id is read under the tenant scope.
        if (! empty($filters['resend_failed_of'])) {
            $source = MessageCampaign::where('uuid', (string) $filters['resend_failed_of'])->value('id');
            $related = MessageCampaign::where('filters->resend_failed_of', (string) $filters['resend_failed_of'])->pluck('id')->push($source)->filter()->all();

            $q->whereIn('id', LeadMessage::query()->where('message_campaign_id', $source ?? 0)->where('status', 'failed')->select('lead_id'))
                ->whereNotIn('id', LeadMessage::query()->whereIn('message_campaign_id', $related)->where('status', '<>', 'failed')->select('lead_id'));
        }

        // A follow-up: the people that campaign emailed (and did not fail) who have not written back since it went out.
        // The source id is read under the tenant scope, so another workspace's campaign id matches nobody.
        if (! empty($filters['follow_up_of'])) {
            $source = MessageCampaign::where('uuid', (string) $filters['follow_up_of'])->first();
            $since = $source?->approved_at ?? $source?->created_at ?? now();

            $q->whereIn('id', LeadMessage::query()->where('message_campaign_id', $source?->id ?? 0)->where('status', '<>', 'failed')->select('lead_id'))
                ->whereNotIn('id', LeadMessage::query()->where('direction', 'inbound')->where('created_at', '>=', $since)->select('lead_id'));
        }

        return $q;
    }

    /** @return array{count:int,capped:bool} */
    public function size(array $filters): array
    {
        $n = $this->query($filters)->count();

        return ['count' => min($n, self::MAX), 'capped' => $n > self::MAX];
    }
}
