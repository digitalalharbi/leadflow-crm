<?php

namespace App\Domain\Messaging;

use App\Models\Lead;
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

        return $q;
    }

    /** @return array{count:int,capped:bool} */
    public function size(array $filters): array
    {
        $n = $this->query($filters)->count();

        return ['count' => min($n, self::MAX), 'capped' => $n > self::MAX];
    }
}
