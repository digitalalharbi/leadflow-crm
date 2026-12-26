<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The archive is a copy: the count and the content match, the original stays, a second run adds nothing. */
class AuditArchiveTest extends TestCase
{
    use RefreshDatabase;

    private function entry(array $tenant, string $action, int $daysAgo): AuditLog
    {
        return $this->asTenant($tenant['tenant'], function () use ($action, $daysAgo) {
            $row = AuditLog::create(['action' => $action, 'changes' => ['k' => 'v'], 'ip' => '10.0.0.1']);
            DB::table('audit_logs')->where('id', $row->id)->update(['created_at' => now()->subDays($daysAgo)]);

            return $row;
        });
    }

    public function test_with_no_window_set_nothing_is_copied(): void
    {
        $a = $this->provisionTenant('Archive A');
        $this->entry($a, 'x.old', 400);

        $this->artisan('leadflow:archive-audit')->assertExitCode(0);

        $this->assertSame(0, DB::table('audit_logs_archive')->count());
    }

    public function test_old_rows_are_copied_whole_and_nothing_is_deleted(): void
    {
        $a = $this->provisionTenant('Archive A');
        $b = $this->provisionTenant('Archive B');
        $oldA = $this->entry($a, 'a.old', 400);
        $oldB = $this->entry($b, 'b.old', 500);
        $this->entry($a, 'a.recent', 5);

        $before = DB::table('audit_logs')->count();

        $this->artisan('leadflow:archive-audit', ['--days' => 365])->assertExitCode(0);

        $this->assertSame($before, DB::table('audit_logs')->count(), 'the trail is untouched');
        $this->assertSame(2, DB::table('audit_logs_archive')->count());
        $this->assertSame(0, DB::table('audit_logs_archive')->where('action', 'a.recent')->count());

        // Restore check: every archived row matches its original, and keeps its own workspace.
        foreach ([[$oldA, $a], [$oldB, $b]] as [$orig, $ws]) {
            $copy = DB::table('audit_logs_archive')->where('original_id', $orig->id)->first();
            $src = DB::table('audit_logs')->where('id', $orig->id)->first();
            $this->assertSame($src->uuid, $copy->uuid);
            $this->assertSame($src->action, $copy->action);
            $this->assertSame($src->changes, $copy->changes);
            $this->assertSame($src->ip, $copy->ip);
            $this->assertSame($ws['tenant']->id, (int) $copy->tenant_id);
        }
    }

    public function test_running_it_again_adds_nothing(): void
    {
        $a = $this->provisionTenant('Archive A');
        $this->entry($a, 'a.old', 400);

        $this->artisan('leadflow:archive-audit', ['--days' => 365])->assertExitCode(0);
        $this->artisan('leadflow:archive-audit', ['--days' => 365])->assertExitCode(0);

        $this->assertSame(1, DB::table('audit_logs_archive')->count());
    }
}
