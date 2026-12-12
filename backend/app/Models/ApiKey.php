<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A key a company issued to reach its own data through `/api/v1/public`. The key itself is never stored; see ApiKeys.
 */
class ApiKey extends Model
{
    use BelongsToTenant, HasUuid;

    /** What a key may be allowed to do. Read scopes never include a write. */
    public const SCOPES = [
        'leads:read', 'leads:write', 'projects:read', 'visits:read', 'reservations:read', 'revenue:read',
        // Used by the MCP tools only.
        'notes:write', 'tasks:write',
        // The MCP's app tools: everything listed in AppAccess, as the person who issued the key.
        'app:read', 'app:write',
    ];

    /** Calls a minute when the key does not set its own. */
    public const DEFAULT_RATE = 120;

    protected $fillable = ['name', 'prefix', 'key_hash', 'scopes', 'expires_at', 'last_used_at', 'last_used_ip', 'revoked_at', 'created_by', 'allowed_ips', 'rate_limit_per_minute', 'oauth_client_id', 'refresh_hash', 'refresh_expires_at'];

    protected $hidden = ['key_hash', 'refresh_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'allowed_ips' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    /** Whether a call from this address may use the key: any address when no list was set, else one on the list. */
    public function allowsIp(?string $ip): bool
    {
        $list = array_values(array_filter((array) ($this->allowed_ips ?? []), 'is_string'));

        return $list === [] || ($ip !== null && IpUtils::checkIp($ip, $list));
    }
}
