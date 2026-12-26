<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies audit rows older than the window into `audit_logs_archive`. Never deletes: the trail in `audit_logs` stays whole.
 * Safe to run again; a row already copied is skipped. With no window set (the default) it copies nothing.
 */
class ArchiveAuditLogs extends Command
{
    protected $signature = 'leadflow:archive-audit {--days= : copy rows older than this many days}';

    protected $description = 'Copies old audit rows into the archive table (never deletes)';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('retention.audit_archive_days'));

        if ($days < 1) {
            $this->info('audit_archive copied=0 (no window set)');

            return self::SUCCESS;
        }

        $copied = DB::affectingStatement(
            'INSERT INTO audit_logs_archive (original_id, uuid, tenant_id, user_id, action, auditable_type, auditable_id, changes, ip, user_agent, created_at, updated_at, archived_at)
             SELECT id, uuid, tenant_id, user_id, action, auditable_type, auditable_id, changes, ip, user_agent, created_at, updated_at, NOW()
             FROM audit_logs WHERE created_at < ? ON CONFLICT (original_id) DO NOTHING',
            [now()->subDays($days)]
        );

        $this->info("audit_archive copied={$copied} window_days={$days}");

        return self::SUCCESS;
    }
}
