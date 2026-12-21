<?php

namespace App\Jobs;

use App\Domain\Messaging\CampaignAudience;
use App\Models\Lead;
use App\Models\MessageCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Email\EmailSender;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/** Writes the campaign's email for each lead, spread out in time; a lead that cannot be emailed is counted, not retried. */
class RunMessageCampaign implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $campaignId, public int $tenantId) {}

    public function handle(TenantContext $context, CampaignAudience $audience, EmailSender $sender): void
    {
        $tenant = Tenant::findOrFail($this->tenantId);

        $context->withTenant($tenant, function () use ($audience, $sender) {
            $campaign = MessageCampaign::with('template')->find($this->campaignId);

            // Only one worker takes an approved campaign; a second delivery finds it already sending.
            if (! $campaign || MessageCampaign::whereKey($campaign->id)->where('status', 'approved')->update(['status' => 'sending']) !== 1) {
                return;
            }

            $actor = User::find($campaign->approved_by);
            $queued = 0;
            $skipped = 0;
            $position = 0;

            $audience->query((array) $campaign->filters)->orderBy('id')->limit(CampaignAudience::MAX)->get()
                ->each(function (Lead $lead) use ($campaign, $sender, $actor, &$queued, &$skipped, &$position) {
                    try {
                        // A few seconds apart, so a large list never leaves the server in one burst.
                        $sender->sendSaved($lead, $campaign->template, $actor, at: now()->addSeconds(5 + $position * 3), campaignId: $campaign->id);
                        $queued++;
                        $position++;
                    } catch (RuntimeException) {
                        $skipped++;
                    }
                });

            $campaign->forceFill(['status' => 'done', 'queued_count' => $queued, 'skipped_count' => $skipped, 'finished_at' => now()])->save();
        });
    }
}
