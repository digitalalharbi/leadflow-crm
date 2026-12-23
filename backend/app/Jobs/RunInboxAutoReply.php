<?php

namespace App\Jobs;

use App\Domain\Inbox\AutoReplies;
use App\Models\InboxAutoReply;
use App\Models\Tenant;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Sends one planned auto-reply in its own workspace, when its hour comes. */
class RunInboxAutoReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $autoReplyId) {}

    public function handle(AutoReplies $replies, TenantContext $context): void
    {
        // A worker has no request to resolve a tenant from: the row is read unscoped and the tenant set from it.
        $row = InboxAutoReply::withoutGlobalScopes()->find($this->autoReplyId);

        if (! $row || $row->status !== InboxAutoReply::PENDING) {
            return;
        }

        $tenant = $context->withoutScope(fn () => Tenant::find($row->tenant_id));

        if ($tenant) {
            $context->withTenant($tenant, fn () => $replies->run(InboxAutoReply::query()->find($this->autoReplyId) ?? $row));
        }
    }

    /** An auto-reply that crashed is stopped with the reason, so the thread shows one that never went rather than one still waiting. */
    public function failed(?Throwable $e): void
    {
        $row = InboxAutoReply::withoutGlobalScopes()->find($this->autoReplyId);

        if ($row && $row->status === InboxAutoReply::PENDING) {
            $row->forceFill(['status' => InboxAutoReply::STOPPED, 'reason' => mb_substr(JobFailures::reason($e), 0, 200), 'resolved_at' => now()])->saveQuietly();
        }

        JobFailures::record($row?->tenant_id, 'RunInboxAutoReply', $e, $row);
    }
}
