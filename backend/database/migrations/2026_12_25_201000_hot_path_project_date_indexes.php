<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Project-and-date reads on the two largest tables (a project's leads by day, a project's
 * tracking events by day) had only a tenant-and-project or tenant-and-date index. Additive and
 * built CONCURRENTLY so production writes are never blocked; IF NOT EXISTS makes a re-run safe.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS leads_tenant_project_created_idx ON leads (tenant_id, project_id, created_at)');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS tracking_events_tenant_project_occurred_idx ON tracking_events (tenant_id, project_id, occurred_at)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS leads_tenant_project_created_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS tracking_events_tenant_project_occurred_idx');
    }
};
