<?php

namespace App\Domain\Platform;

use Illuminate\Support\Facades\DB;

/**
 * How many workspaces use each provider's app, and in what state: for the platform owner's console only.
 *
 * It reads across workspaces on purpose (the one place the platform owner may), through plain queries that select
 * names and states and never a credential column. A workspace appears by name and state; nothing it holds does.
 */
class PlatformAppStatus
{
    public const CONNECTED = 'connected';

    public const RECONNECT = 'reconnect';

    public const ERROR = 'error';

    public const IDLE = 'idle';

    /** The most workspaces listed per provider; the counts always cover all of them. */
    private const LIST_LIMIT = 8;

    /** @return array{total:int,connected:int,reconnect:int,error:int,workspaces:list<array{name:string,state:string,at:?string}>} */
    public function for(string $provider): array
    {
        $rows = match ($provider) {
            'gmail', 'outlook' => $this->integrationRows($provider),
            'google_sheets' => $this->integrationRows('google_sheets'),
            default => $this->adRows($provider === 'google_ads' ? 'google_ads' : $provider),
        };

        $counts = array_count_values(array_column($rows, 'state'));

        return [
            'total' => count($rows),
            'connected' => $counts[self::CONNECTED] ?? 0,
            'reconnect' => $counts[self::RECONNECT] ?? 0,
            'error' => $counts[self::ERROR] ?? 0,
            // Trouble first: the owner opens this to find what needs a hand.
            'workspaces' => array_slice($this->worstFirst($rows), 0, self::LIST_LIMIT),
        ];
    }

    /** @return list<array{name:string,state:string,at:?string}> */
    private function adRows(string $platform): array
    {
        return DB::table('ad_connections as c')
            ->join('tenants as t', 't.id', '=', 'c.tenant_id')
            ->where('c.platform', $platform)
            ->get(['t.name', 'c.is_active', 'c.config', 'c.last_error', 'c.last_sync_ok_at', 'c.updated_at'])
            ->map(function ($r) {
                $config = is_string($r->config) ? (json_decode($r->config, true) ?: []) : [];

                $state = match (true) {
                    ($config['needs_reconnect'] ?? false) === true => self::RECONNECT,
                    filled($r->last_error) => self::ERROR,
                    (bool) $r->is_active => self::CONNECTED,
                    default => self::IDLE,
                };

                return ['name' => (string) $r->name, 'state' => $state, 'at' => $r->last_sync_ok_at ?? $r->updated_at];
            })->all();
    }

    /** @return list<array{name:string,state:string,at:?string}> */
    private function integrationRows(string $provider): array
    {
        return DB::table('integrations as i')
            ->join('tenants as t', 't.id', '=', 'i.tenant_id')
            ->where('i.provider', $provider)
            ->where('i.status', '!=', 'not_connected')
            ->get(['t.name', 'i.status', 'i.is_active', 'i.last_error', 'i.last_synced_at', 'i.updated_at'])
            ->map(fn ($r) => [
                'name' => (string) $r->name,
                'state' => match (true) {
                    $r->status === 'error' || filled($r->last_error) => self::ERROR,
                    $r->status === 'connected' && $r->is_active => self::CONNECTED,
                    default => self::IDLE,
                },
                'at' => $r->last_synced_at ?? $r->updated_at,
            ])->all();
    }

    /** @param list<array{name:string,state:string,at:?string}> $rows */
    private function worstFirst(array $rows): array
    {
        $rank = [self::RECONNECT => 0, self::ERROR => 1, self::IDLE => 2, self::CONNECTED => 3];
        usort($rows, fn ($a, $b) => [$rank[$a['state']], $a['name']] <=> [$rank[$b['state']], $b['name']]);

        return $rows;
    }
}
