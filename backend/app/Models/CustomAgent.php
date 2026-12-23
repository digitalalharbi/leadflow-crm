<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An agent a workspace wrote for itself. Its limits live in App\Domain\Agents\Custom\CustomAgentGuardrails. */
class CustomAgent extends Model
{
    use BelongsToTenant, HasUuid;

    protected $fillable = ['name', 'role', 'tools', 'trigger', 'trigger_config', 'mode', 'is_paused', 'created_by', 'last_run_at', 'last_outcome', 'retry_count', 'retry_at'];

    protected function casts(): array
    {
        return ['tools' => 'array', 'trigger_config' => 'array', 'is_paused' => 'boolean', 'last_run_at' => 'datetime', 'retry_at' => 'datetime'];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(CustomAgentRun::class)->latest('id');
    }
}
