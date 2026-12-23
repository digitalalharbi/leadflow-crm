<?php

namespace App\Domain\Repairs;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way a repair writes: named columns on named tables, inside one tenant, and only while the row still holds
 * the value the preview showed. A row that changed since (a person edited it, another repair ran) is left alone and
 * counted as stale; nothing is overwritten on a guess. Undo is the same write backwards under the same guard.
 *
 * The allow-list is deliberately short: a repair never touches a provider payload, a phone, a name or any column that
 * is the original record of what a customer or a platform sent.
 */
final class Edits
{
    public const COLUMNS = [
        'leads' => [
            'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name',
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'click_id',
            'campaign_ref_id', 'ad_set_ref_id', 'ad_ref_id',
            'status', 'first_contact_at', 'last_contact_at', 'won_at', 'lost_at', 'handed_off_at',
            // A merge also moves what the kept lead carries from the duplicate.
            'email', 'city', 'project_id', 'budget_min', 'budget_max', 'email_opt_out_at', 'whatsapp_opt_out_at',
            'platform', 'source', 'first_response_at', 'qualified_at', 'next_follow_up_at', 're_engaged_count', 'tags',
            'deal_value_minor', 'score', 'temperature', 'qualification_status', 'stage_entered_at',
        ],
        'email_deliveries' => ['status', 'failed_at', 'last_error'],
        'lead_messages' => ['status', 'failed_at', 'failure_code', 'failure_reason'],
    ];

    /**
     * Writes every edit, one row at a time, each guarded by the value the preview showed.
     *
     * @param  list<array{table:string,id:int,field:string,before:?string,after:?string}>  $edits
     * @return array{applied:list<array>,stale:int}
     */
    public static function write(array $edits, int $tenantId): array
    {
        $applied = [];
        $stale = 0;

        foreach (self::grouped($edits) as [$table, $id, $rows]) {
            self::assertAllowed($table, $rows);

            $query = DB::table($table)->where('id', $id)->where('tenant_id', $tenantId);
            $set = ['updated_at' => now()];

            foreach ($rows as $row) {
                $query->whereRaw("\"{$row['field']}\"::text is not distinct from ?", [$row['before']]);
                $set[$row['field']] = $row['after'];
            }

            if ($query->update($set) === 1) {
                array_push($applied, ...$rows);
            } else {
                $stale++;
            }
        }

        return ['applied' => $applied, 'stale' => $stale];
    }

    /**
     * Puts the previous values back, field by field, only where the field still holds what the repair wrote.
     *
     * @param  list<array{table:string,id:int,field:string,before:?string,after:?string}>  $edits
     * @return array{restored:int,conflicts:int}
     */
    public static function revert(array $edits, int $tenantId): array
    {
        $restored = 0;
        $conflicts = 0;

        // One row at a time, all its fields in one statement: a row's columns constrain each other (a lead "contacted"
        // must hold a contact time), so they go back together, each only if it still holds what the repair wrote.
        foreach (self::grouped($edits) as [$table, $id, $rows]) {
            self::assertAllowed($table, $rows);

            $current = self::read($table, $id, $tenantId, array_column($rows, 'field'));
            $back = array_values(array_filter($rows, fn ($row) => array_key_exists($row['field'], $current) && $current[$row['field']] === $row['after']));
            $conflicts += count($rows) - count($back);

            if ($back === []) {
                continue;
            }

            $query = DB::table($table)->where('id', $id)->where('tenant_id', $tenantId);
            $set = ['updated_at' => now()];

            foreach ($back as $row) {
                $query->whereRaw("\"{$row['field']}\"::text is not distinct from ?", [$row['after']]);
                $set[$row['field']] = $row['before'];
            }

            $query->update($set) === 1 ? $restored += count($back) : $conflicts += count($back);
        }

        return ['restored' => $restored, 'conflicts' => $conflicts];
    }

    /**
     * The columns of one row as the database holds them, as text.
     *
     * @param  list<string>  $fields
     * @return array<string,?string>
     */
    public static function read(string $table, int $id, int $tenantId, array $fields): array
    {
        self::assertAllowed($table, array_map(fn ($f) => ['field' => $f], $fields));

        $row = DB::table($table)->where('id', $id)->where('tenant_id', $tenantId)
            ->selectRaw(implode(', ', array_map(fn ($f) => "\"{$f}\"::text as \"{$f}\"", $fields)))->first();

        return $row ? (array) $row : [];
    }

    /**
     * What differs between two readings of one row, as edits.
     *
     * @param  array<string,?string>  $before
     * @param  array<string,?string>  $after
     * @return list<array{table:string,id:int,field:string,before:?string,after:?string}>
     */
    public static function diff(string $table, int $id, array $before, array $after): array
    {
        $out = [];

        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $out[] = ['table' => $table, 'id' => $id, 'field' => $field, 'before' => $before[$field] ?? null, 'after' => $value];
            }
        }

        return $out;
    }

    /** A moment as the database stores it: UTC wall clock. */
    public static function time(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->utc()->format('Y-m-d H:i:s');
    }

    /** @return list<array{0:string,1:int,2:list<array>}> */
    private static function grouped(array $edits): array
    {
        $groups = [];

        foreach ($edits as $edit) {
            $groups[$edit['table'].':'.$edit['id']][] = $edit;
        }

        return array_values(array_map(fn (array $rows) => [$rows[0]['table'], (int) $rows[0]['id'], $rows], $groups));
    }

    private static function assertAllowed(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            if (! in_array($row['field'], self::COLUMNS[$table] ?? [], true)) {
                throw new InvalidArgumentException("A repair may not write {$table}.{$row['field']}.");
            }
        }
    }
}
