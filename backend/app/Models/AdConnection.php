<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * The credentials and evidence for managing campaigns on one ad platform.
 *
 * Credentials are encrypted at rest and never serialised.
 */
class AdConnection extends Model
{
    use BelongsToTenant, HasUuid;

    protected $fillable = ['platform', 'credentials', 'config', 'mode', 'is_active', 'last_test_ok_at', 'last_sync_ok_at', 'last_error', 'pending_credentials', 'migration_state', 'migration_note', 'migration_at'];

    protected $hidden = ['credentials', 'pending_credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'pending_credentials' => 'encrypted:array',
            'migration_at' => 'datetime',
            'config' => 'array',
            'is_active' => 'boolean',
            'last_test_ok_at' => 'datetime',
            'last_sync_ok_at' => 'datetime',
        ];
    }

    /** A credential's name => where this platform's own app keeps it, for connections made by approval. */
    private const APP_CREDENTIALS = [
        'app_id' => 'app_id', 'secret' => 'app_secret', 'client_id' => 'client_id', 'client_secret' => 'client_secret', 'developer_token' => 'developer_token',
        'consumer_key' => 'consumer_key', 'consumer_secret' => 'consumer_secret',
    ];

    public function credential(string $key): mixed
    {
        $own = data_get($this->credentials, $key);

        // Read from the server's environment when needed, so the platform's secret is never copied into a company's row.
        if (blank($own) && $this->setting('via') === 'oauth' && isset(self::APP_CREDENTIALS[$key])) {
            return config("integrations.{$this->platform}.".self::APP_CREDENTIALS[$key]);
        }

        return $own;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    public function isSandbox(): bool
    {
        return $this->mode === 'sandbox';
    }

    /**
     * The workspace's connection for a platform.
     *
     * For Meta, a lead-source integration that already holds a Marketing API
     * token stands in until a dedicated connection is made — so a workspace that
     * connected Meta once does not have to paste the same token twice. That
     * stand-in is never saved.
     */
    public static function for(string $platform): ?self
    {
        $own = static::query()->where('platform', $platform)->where('is_active', true)->first();

        if ($own !== null || $platform !== 'meta') {
            return $own;
        }

        $integration = Integration::query()->where('provider', 'meta')->where('is_active', true)->first();
        $token = $integration ? data_get($integration->credentials, 'access_token') : null;

        if (! $token) {
            return null;
        }

        $standIn = new static(['platform' => 'meta', 'credentials' => ['access_token' => $token], 'config' => [], 'mode' => 'live', 'is_active' => true]);
        $standIn->exists = false;

        return $standIn;
    }

    /** @return list<self> every connection the sync should visit, stand-ins included */
    public static function active(): array
    {
        $rows = static::query()->where('is_active', true)->get()->keyBy('platform');

        if (! $rows->has('meta') && ($meta = static::for('meta'))) {
            $rows->put('meta', $meta);
        }

        return $rows->values()->all();
    }
}
