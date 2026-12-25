<?php

namespace Tests\Feature;

use App\Models\Project;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The index swap of #547 (`2026_12_25_112000_create_contacts_and_opportunities`) on a realistic volume, in the isolated test
 * database only (the whole test runs in a transaction that is rolled back; no production data, no shared database).
 *
 *   before: UNIQUE (tenant_id, phone_normalized)                      -- one lead per person per workspace
 *   after : UNIQUE (tenant_id, coalesce(project_id,0), phone_normalized) -- one lead per person per PROJECT
 *
 * The test rebuilds the "before" shape, loads 50,000 leads (soft-deleted ones, leads with no number and leads with no project
 * included), runs the two statements of the migration with their timings and the lock each one takes, then proves what the new
 * index allows (the same person in another project) and still refuses (the same person twice in one project, or twice with no
 * project), and that the migration's own `down()` refuses to run once a person has opportunities in several projects.
 *
 * Numbers for the notes: run with `MIGRATION_547_REPORT=1` and read the lines starting `MIGRATION_547`. See docs/MIGRATION_547_NOTES.md.
 */
class Migration547SafetyTest extends TestCase
{
    use RefreshDatabase;

    private const ROWS = 50_000;

    private const MIGRATION = 'database/migrations/2026_12_25_112000_create_contacts_and_opportunities.php';

    private function say(string $line): void
    {
        if (getenv('MIGRATION_547_REPORT')) {
            fwrite(STDERR, 'MIGRATION_547 '.$line."\n");
        }
    }

    /** The strongest lock this transaction holds on a relation, by name. */
    private function lockOn(string $relation): array
    {
        return array_map(fn ($r) => $r->mode, DB::select(
            'select l.mode from pg_locks l join pg_class c on c.oid = l.relation where c.relname = ? and l.pid = pg_backend_pid() and l.granted order by l.mode',
            [$relation],
        ));
    }

    private function backToTheOldShape(): void
    {
        DB::statement('drop index leads_tenant_project_phone_unique');
        DB::statement('alter table leads add constraint leads_tenant_phone_unique unique (tenant_id, phone_normalized)');
    }

    /** 50k leads that satisfy the OLD index: one number once per workspace, spread over projects, with the awkward rows in. */
    private function load(int $tenantA, int $tenantB): void
    {
        $started = microtime(true);
        foreach ([[$tenantA, 0], [$tenantB, 100_000]] as [$tenant, $offset]) {
            $half = intdiv(self::ROWS, 2);
            DB::statement(<<<'SQL'
                insert into leads (uuid, tenant_id, full_name, phone_normalized, project_id, status, first_contact_at, created_at, updated_at, deleted_at)
                select gen_random_uuid(), ?, 'lead '||g,
                       case when g % 50 = 0 then null else '+9665'||lpad((? + g)::text, 8, '0') end,
                       null,
                       'new', null, now() - (g % 90) * interval '1 day', now(),
                       case when g % 25 = 0 then now() else null end
                from generate_series(1, ?) g
                SQL, [$tenant, $offset, $half]);
        }
        $this->say(sprintf('load rows=%d seconds=%.2f', DB::table('leads')->count(), microtime(true) - $started));
    }

    public function test_the_index_swap_on_fifty_thousand_leads_is_correct_bounded_and_reversible_only_while_safe(): void
    {
        $a = $this->provisionTenant('Mig A');
        $b = $this->provisionTenant('Mig B');
        $project = fn (array $t, string $n) => $this->asTenant($t['tenant'], fn () => Project::create(['name' => $n])->id);
        $pa1 = $project($a, 'A1');
        $pa2 = $project($a, 'A2');

        $this->backToTheOldShape();
        $this->load($a['tenant']->id, $b['tenant']->id);
        // Spread over projects after the load (the old index does not care which project a number is in).
        DB::update('update leads set project_id = case when id % 3 = 0 then ?::bigint when id % 3 = 1 then ?::bigint else null end where tenant_id = ?', [$pa1, $pa2, $a['tenant']->id]);
        $total = DB::table('leads')->count();
        $this->assertGreaterThanOrEqual(self::ROWS, $total);

        // The migration file still says what this test replays (if someone edits the swap, this fails and the notes must be redone).
        $source = file_get_contents(base_path(self::MIGRATION));
        $this->assertStringContainsString('create unique index leads_tenant_project_phone_unique on leads (tenant_id, coalesce(project_id, 0), phone_normalized)', $source);
        $this->assertStringContainsString('alter table leads drop constraint leads_tenant_phone_unique', $source);
        $this->assertLessThan(strpos($source, 'alter table leads drop constraint'), strpos($source, 'create unique index'), 'the new index exists before the old one goes: there is never a moment with no uniqueness at all');

        // Step 1 — build the new index (a plain CREATE UNIQUE INDEX: a SHARE lock, reads continue, writes wait).
        $t0 = microtime(true);
        DB::statement('create unique index leads_tenant_project_phone_unique on leads (tenant_id, coalesce(project_id, 0), phone_normalized)');
        $build = microtime(true) - $t0;

        // Step 2 — drop the old constraint (a short ACCESS EXCLUSIVE lock; nothing is rebuilt).
        $t1 = microtime(true);
        DB::statement('alter table leads drop constraint leads_tenant_phone_unique');
        $drop = microtime(true) - $t1;
        // (ALTER TABLE ... DROP CONSTRAINT takes ACCESS EXCLUSIVE by PostgreSQL's rules; it rewrites nothing, so it is held for milliseconds.)

        $this->say(sprintf('rows=%d build_index_seconds=%.3f drop_constraint_seconds=%.3f', $total, $build, $drop));
        $this->assertLessThan(30.0, $build, 'the build at 50k rows is seconds, not minutes');
        $this->assertLessThan(5.0, $drop);

        // Nothing was lost or changed by the swap.
        $this->assertSame($total, DB::table('leads')->count());

        // What the new index allows: the same person in another project.
        $someone = DB::table('leads')->where('tenant_id', $a['tenant']->id)->where('project_id', $pa1)->whereNotNull('phone_normalized')->value('phone_normalized');
        $row = fn (?int $project, ?string $phone, int $tenant) => DB::table('leads')->insert(['uuid' => (string) str()->uuid(), 'tenant_id' => $tenant, 'full_name' => 'x', 'phone_normalized' => $phone, 'project_id' => $project, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($row($pa2, $someone, $a['tenant']->id), 'the same person in a second project is a second opportunity');
        // And the same number in ANOTHER workspace was never a conflict.
        $this->assertTrue($row(null, $someone, $b['tenant']->id));

        // What it still refuses (each in its own savepoint, so the transaction goes on).
        $refuses = function (callable $insert) {
            DB::beginTransaction();
            try {
                $insert();
                DB::rollBack();

                return false;
            } catch (QueryException $e) {
                DB::rollBack();

                return str_contains($e->getMessage(), 'leads_tenant_project_phone_unique');
            }
        };
        $this->assertTrue($refuses(fn () => $row($pa2, $someone, $a['tenant']->id)), 'the same person twice in one project');
        $noProject = DB::table('leads')->where('tenant_id', $a['tenant']->id)->whereNull('project_id')->whereNotNull('phone_normalized')->value('phone_normalized');
        $this->assertTrue($refuses(fn () => $row(null, $noProject, $a['tenant']->id)), 'the same person twice with no project (project 0)');
        $trashed = DB::table('leads')->where('tenant_id', $a['tenant']->id)->whereNotNull('deleted_at')->whereNotNull('phone_normalized')->first();
        $this->assertTrue($refuses(fn () => $row($trashed->project_id, $trashed->phone_normalized, $a['tenant']->id)), 'a soft-deleted lead still holds its number, as before');
        // Rows without a number never collide with each other.
        $this->assertTrue($row($pa1, null, $a['tenant']->id) && $row($pa1, null, $a['tenant']->id));

        // The duplicate-finder's shape of query uses the new index (no sequential scan of 50k rows). The plan is read on a copy of the
        // same rows with the same index definition: an index built after rows were updated in the SAME transaction is marked
        // `indcheckxmin` and PostgreSQL will not use it until that transaction ends, whatever the statistics say.
        $definition = DB::scalar("select pg_get_indexdef('leads_tenant_project_phone_unique'::regclass)");
        $columns = substr($definition, strpos($definition, 'USING btree'));
        DB::statement('create temporary table leads_plan_probe as select id, tenant_id, project_id, phone_normalized from leads');
        DB::statement('create unique index leads_plan_probe_unique on leads_plan_probe '.$columns);
        DB::statement('analyze leads_plan_probe');
        $plan = collect(DB::select('explain select id from leads_plan_probe where tenant_id = ? and coalesce(project_id, 0) = ? and phone_normalized = ?', [$a['tenant']->id, $pa1, $someone]))->pluck('QUERY PLAN')->implode("\n");
        $this->say('plan='.str_replace("\n", ' | ', $plan));
        $this->assertStringContainsString('leads_plan_probe_unique', $plan);

        // The migration's down() refuses once one person has opportunities in two projects (it throws before touching anything).
        $migration = require base_path(self::MIGRATION);
        $this->assertSame(2, (int) DB::table('leads')->where('tenant_id', $a['tenant']->id)->where('phone_normalized', $someone)->count());
        DB::beginTransaction();
        try {
            $migration->down();
            $this->fail('down() must refuse while a person has several opportunities');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot restore', $e->getMessage());
        } finally {
            DB::rollBack();
        }
        $this->assertTrue((bool) DB::selectOne("select to_regclass('leads_tenant_project_phone_unique') is not null as present")->present, 'and the new index is still there after a refused down()');
    }

    /**
     * What the two statements do to OTHER sessions, shown with real second and third connections on a committed scratch table
     * (the swap itself cannot be watched from inside one transaction: locks accumulate until it ends). The scratch table has the
     * columns the index reads, 50,000 rows and the old constraint; it is dropped in `finally`.
     */
    public function test_while_the_index_builds_readers_go_on_and_writers_wait_and_the_drop_is_the_only_exclusive_step(): void
    {
        $base = config('database.connections.'.config('database.default'));
        config(['database.connections.mig547_ddl' => $base, 'database.connections.mig547_other' => $base]);
        $ddl = DB::connection('mig547_ddl');
        $other = DB::connection('mig547_other');
        $table = 'mig547_probe_'.substr(md5((string) microtime(true)), 0, 8);

        try {
            $ddl->statement("create table {$table} (id bigserial primary key, tenant_id bigint not null, project_id bigint null, phone_normalized varchar(32) null)");
            $ddl->statement("insert into {$table} (tenant_id, project_id, phone_normalized) select 1, null, '+9665'||lpad(g::text, 8, '0') from generate_series(1, ".self::ROWS.') g');
            $ddl->statement("alter table {$table} add constraint {$table}_old unique (tenant_id, phone_normalized)");

            $modes = fn ($c) => array_map(fn ($r) => $r->mode, $c->select('select l.mode from pg_locks l join pg_class k on k.oid = l.relation where k.relname = ? and l.pid = pg_backend_pid() and l.granted', [$table]));
            $other->statement("set lock_timeout = '300ms'");

            // Step 1 held open: a reader gets through, a writer is refused by the lock.
            $ddl->beginTransaction();
            $ddl->statement("create unique index {$table}_new on {$table} (tenant_id, coalesce(project_id, 0), phone_normalized)");
            $step1 = $modes($ddl);
            $this->assertContains('ShareLock', $step1);
            $this->assertNotContains('AccessExclusiveLock', $step1);
            $this->assertSame(self::ROWS, (int) $other->selectOne("select count(*) c from {$table}")->c, 'readers are not blocked while the index builds');
            $writerWaited = false;
            try {
                $other->statement("insert into {$table} (tenant_id, phone_normalized) values (9, '+966500000001')");
            } catch (QueryException $e) {
                $writerWaited = str_contains($e->getMessage(), 'lock timeout') || str_contains($e->getMessage(), '55P03');
            }
            $this->assertTrue($writerWaited, 'a writer waits for a plain CREATE UNIQUE INDEX');
            $ddl->rollBack();

            // Step 2 held open: even a reader waits, which is why it must be short (it rewrites nothing).
            $ddl->beginTransaction();
            $t = microtime(true);
            $ddl->statement("alter table {$table} drop constraint {$table}_old");
            $dropSeconds = microtime(true) - $t;
            $this->assertContains('AccessExclusiveLock', $modes($ddl));
            $readerWaited = false;
            try {
                $other->selectOne("select count(*) c from {$table}");
            } catch (QueryException $e) {
                $readerWaited = str_contains($e->getMessage(), 'lock timeout') || str_contains($e->getMessage(), '55P03');
            }
            $this->assertTrue($readerWaited);
            $ddl->rollBack();
            $this->say(sprintf('probe rows=%d drop_constraint_seconds=%.4f writers_wait_during_build=yes readers_wait_during_build=no readers_wait_during_drop=yes', self::ROWS, $dropSeconds));
        } finally {
            if ($ddl->transactionLevel() > 0) {
                $ddl->rollBack();
            }
            $ddl->statement("drop table if exists {$table}");
            DB::purge('mig547_ddl');
            DB::purge('mig547_other');
        }
    }
}
