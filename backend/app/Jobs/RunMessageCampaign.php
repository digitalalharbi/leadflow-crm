<?php

namespace App\Jobs;

use App\Domain\Exports\ActingScope;
use App\Domain\Messaging\CampaignAudience;
use App\Domain\Messaging\ChannelHealth;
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
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Writes the campaign's email for each lead, spread out in time; a lead that cannot be emailed is counted, not retried. */
class RunMessageCampaign implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $campaignId, public int $tenantId) {}

    public function handle(TenantContext $context, CampaignAudience $audience, EmailSender $sender, ?ActingScope $acting = null): void
    {
        $acting ??= app(ActingScope::class);
        $tenant = Tenant::findOrFail($this->tenantId);

        $context->withTenant($tenant, function () use ($audience, $sender, $acting, $tenant) {
            $campaign = MessageCampaign::with('template')->find($this->campaignId);

            // A scheduled campaign waits for its time; the delayed job and the sweep both come back for it.
            if (! $campaign || ($campaign->status === 'scheduled' && $campaign->scheduled_at?->isFuture())) {
                return;
            }

            // A mass send is never a probe: while the mail login is being refused, the campaign waits, with the reason on it.
            $health = app(ChannelHealth::class)->read('email');
            if ($health['state'] === 'down') {
                $filters = (array) $campaign->filters;
                $filters['_held'] = ['reason' => $health['group'], 'actor' => $health['actor'], 'failures' => $health['failures'], 'since' => $health['last_failure_at']];
                $campaign->forceFill(['filters' => $filters, 'status' => 'scheduled', 'scheduled_at' => now()->addMinutes(ChannelHealth::PROBE_MINUTES)])->save();

                return;
            }

            // Only one worker takes an approved campaign; a second delivery finds it already sending. A cancelled one is never taken.
            if (MessageCampaign::whereKey($campaign->id)->whereIn('status', ['approved', 'scheduled'])->update(['status' => 'sending']) !== 1) {
                return;
            }

            // It goes out now: the hold, if there was one, is over.
            if (isset(((array) $campaign->filters)['_held'])) {
                $campaign->forceFill(['filters' => array_diff_key((array) $campaign->filters, ['_held' => true])])->save();
            }

            $actor = User::find($campaign->approved_by);
            $queued = 0;
            $skipped = 0;
            $position = 0;

            // The run has no request, so the approver's company and project limits are replayed for it: the people
            // reached are the ones the approved count was taken from, never the whole workspace.
            $scope = (array) (((array) $campaign->filters)[CampaignAudience::SCOPE_KEY] ?? []);
            $leads = null;

            if ($actor !== null && $actor->is_active) {
                try {
                    $leads = $acting->run($actor, $scope['company'] ?? null,
                        fn () => $audience->query((array) $campaign->filters)->with(['project', 'assignee'])->orderBy('id')->limit(CampaignAudience::MAX)->get(),
                        $scope['project'] ?? null);
                } catch (HttpException) {
                    $leads = null;
                }
            }

            // Nobody to answer for the limits (the approver left, or lost the company): nothing goes out.
            if ($leads === null) {
                $campaign->forceFill(['status' => 'failed', 'finished_at' => now()])->save();

                return;
            }

            $leads->each(function (Lead $lead) use ($campaign, $sender, $actor, $tenant, &$queued, &$skipped, &$position) {
                // The sender fills the words from the lead's project, owner and company. Two or more leads loaded together
                // would each fetch those lazily, which the development guard refuses (and a refusal is counted as a
                // skipped lead): project and owner are loaded with the audience, the company is the one already in hand.
                $lead->setRelation('tenant', $tenant);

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
