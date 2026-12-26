<?php

namespace App\Models\Scopes;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\CreativeDraft;
use App\Support\CompanyContext;
use App\Support\ProjectContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Ads, ad sets and creative drafts have no project of their own: they hang off a campaign (a draft, off its ad).
 * They are narrowed through the campaign, so the project and company limits of the request apply to them with the
 * same rule that applies to the campaign, in every list, report, lookup and write. Inert when the request has
 * neither limit, like the scopes it leans on; the tenant scope still holds either way.
 */
class CampaignChainScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (app(ProjectContext::class)->ids() === null && app(CompanyContext::class)->ids() === null) {
            return;
        }

        $table = $model->getTable();

        if ($model instanceof CreativeDraft) {
            $builder->whereIn("{$table}.ad_id", Ad::query()->select('ads.id'));

            return;
        }

        // Campaign carries ProjectScope and CompanyScope, so asking it is asking both.
        $builder->whereIn("{$table}.campaign_id", Campaign::query()->select('campaigns.id'));
    }
}
