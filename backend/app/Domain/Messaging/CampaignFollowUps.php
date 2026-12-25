<?php

namespace App\Domain\Messaging;

use App\Models\MessageCampaign;
use App\Models\MessageCampaignStep;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Support\Str;

/**
 * Writes the draft of every follow-up step that has fallen due. It never sends and never approves: the draft is an
 * ordinary campaign in `draft`, and the audience it counts is who still has not answered. A person approves that
 * audience in the communications centre before one email leaves.
 */
class CampaignFollowUps
{
    public function __construct(private TenantContext $context, private CampaignAudience $audience) {}

    /** @return array{drafted:int,skipped:int} */
    public function run(): array
    {
        $totals = ['drafted' => 0, 'skipped' => 0];

        $tenants = $this->context->withoutScope(fn () => MessageCampaignStep::query()->whereNull('drafted_at')->distinct()->pluck('tenant_id'));

        foreach ($tenants as $tenantId) {
            $tenant = $this->context->withoutScope(fn () => Tenant::query()->find($tenantId));
            if (! $tenant) {
                continue;
            }
            $this->context->withTenant($tenant, function () use (&$totals) {
                foreach (MessageCampaignStep::query()->with('campaign')->whereNull('drafted_at')->orderBy('message_campaign_id')->orderBy('position')->get() as $step) {
                    $result = $this->handle($step);
                    if ($result !== null) {
                        $totals[$result]++;
                    }
                }
            });
        }

        return $totals;
    }

    private function handle(MessageCampaignStep $step): ?string
    {
        // A step follows the campaign before it: the root campaign for the first, the previous step's draft after that.
        $source = $step->position === 1
            ? $step->campaign
            : MessageCampaignStep::query()->with('followUp')->where('message_campaign_id', $step->message_campaign_id)->where('position', $step->position - 1)->first()?->followUp;

        $previousDrafted = $step->position === 1 || MessageCampaignStep::query()->where('message_campaign_id', $step->message_campaign_id)->where('position', $step->position - 1)->whereNotNull('drafted_at')->exists();
        if (! $previousDrafted) {
            return null;
        }

        // The chain ended: an earlier step found nobody, or the campaign it follows was cancelled or failed.
        if (! $source || in_array($source->status, ['cancelled', 'failed'], true)) {
            $step->forceFill(['drafted_at' => now()])->save();

            return 'skipped';
        }

        if ($source->status !== 'done' || $source->finished_at === null || $source->finished_at->copy()->addHours($step->delay_hours)->isFuture()) {
            return null;
        }

        $filters = ['follow_up_of' => $source->uuid];
        $size = $this->audience->size($filters);

        if ($size['count'] === 0) {
            $step->forceFill(['drafted_at' => now()])->save();

            return 'skipped';
        }

        $draft = MessageCampaign::create([
            'name' => Str::limit($step->campaign->name, 90, '').' · '.$step->position,
            'message_template_id' => $step->message_template_id, 'filters' => $filters, 'status' => 'draft',
            'audience_count' => $size['count'], 'created_by' => $step->campaign->created_by,
        ]);
        $step->forceFill(['follow_up_campaign_id' => $draft->id, 'drafted_at' => now()])->save();

        return 'drafted';
    }
}
