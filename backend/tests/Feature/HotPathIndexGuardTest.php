<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The hot and new tables keep an index that leads with the tenant, so a workspace read never scans another's rows. */
class HotPathIndexGuardTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string}> */
    public static function expected(): array
    {
        return [
            'leads by project and day' => ['leads', '(tenant_id, project_id, created_at)'],
            'leads by day' => ['leads', '(tenant_id, created_at)'],
            'tracking events by project and day' => ['tracking_events', '(tenant_id, project_id, occurred_at)'],
            'source events by arrival' => ['lead_source_events', '(tenant_id, received_at)'],
        ];
    }

    /** @dataProvider expected */
    public function test_the_index_exists(string $table, string $columns): void
    {
        $found = DB::table('pg_indexes')->where('tablename', $table)->pluck('indexdef')
            ->contains(fn ($def) => str_contains($def, $columns));

        $this->assertTrue($found, "{$table} has no index containing {$columns}");
    }
}
