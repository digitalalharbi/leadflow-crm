<?php

namespace App\Jobs;

use App\Domain\Exports\ActingScope;
use App\Domain\Messaging\CampaignAudience;
use App\Models\Lead;
use App\Models\MessageCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Email\EmailSender;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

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

            // A scheduled campaign waits for its time; the delayed job and the sweep both come back for it.
            if (! $campaign || ($campaign->status === 'scheduled' && $campaign->scheduled_at?->isFuture())) {
                return;
            }

            // Only one worker takes an approved campaign; a second delivery finds it already sending. A cancelled one is never taken.
            if (MessageCampaign::whereKey($campaign->id)->whereIn('status', ['approved', 'scheduled'])->update(['status' => 'sending']) !== 1) {
                return;
            }

            // The worker has no request, so the company and project limits of the person who approved are re-entered
            // here: the audience they saw and approved is the audience that is written to, never the whole workspace.
            // With nobody to answer for those limits (the approver is gone) nothing goes out.
            $actor = $campaign->approved_by ? User::find($campaign->approved_by) : null;

            if ($actor === null || ! $actor->is_active) {
                $campaign->forceFill(['status' => 'failed', 'finished_at' => now()])->save();

                return;
            }

            $queued = 0;
            $skipped = 0;
            $position = 0;

            app(ActingScope::class)->run($actor, null, function () use ($audience, $campaign, $sender, $actor, &$queued, &$skipped, &$position) {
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
            });

            $campaign->forceFill(['status' => 'done', 'queued_count' => $queued, 'skipped_count' => $skipped, 'finished_at' => now()])->save();
        });
    }

    /** A campaign whose run died is marked failed: "sending" for ever would say it is still going out. What was queued stays queued. */
    public function failed(?Throwable $e): void
    {
        $campaign = MessageCampaign::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->find($this->campaignId);

        if ($campaign && in_array($campaign->status, ['approved', 'scheduled', 'sending'], true)) {
            $campaign->forceFill(['status' => 'failed', 'finished_at' => now()])->save();
        }

        JobFailures::record($this->tenantId, 'RunMessageCampaign', $e, $campaign);
    }
}
