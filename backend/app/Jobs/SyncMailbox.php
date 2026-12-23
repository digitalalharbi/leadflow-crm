<?php

namespace App\Jobs;

use App\Domain\Mail\Mailbox\MailboxInbox;
use App\Models\Integration;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One pass over one workspace's connected mailbox: customers' replies into their leads.
 *
 * A job per mailbox, for the reason sheets have one each: a workspace whose grant was withdrawn must not hold up
 * anybody else's replies, and two passes over one mailbox would only race on its cursor.
 */
class SyncMailbox implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 240;

    public int $tries = 1;

    public function __construct(private readonly int $integrationId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return 'mailbox-'.$this->integrationId;
    }

    public function handle(MailboxInbox $inbox, TenantContext $context): void
    {
        // Outside a request the tenant scope fails closed, so the connection is found without it and then worked inside its own.
        $connection = Integration::withoutGlobalScopes()->with('tenant')->find($this->integrationId);

        if (! $connection || ! $connection->tenant || ! $connection->is_active || $connection->status !== Integration::CONNECTED) {
            return;
        }

        $context->withTenant($connection->tenant, fn () => $inbox->sync($connection));
    }

    /** A pass that died: the connection carries a reason a person can read, and the trail records it. The next round tries again. */
    public function failed(?Throwable $e): void
    {
        $connection = Integration::withoutGlobalScopes()->find($this->integrationId);

        $connection?->forceFill(['last_error' => 'The last read of the mailbox did not finish. It will try again at the next round.'])->saveQuietly();

        JobFailures::record($connection?->tenant_id, 'SyncMailbox', $e, $connection);
    }
}
