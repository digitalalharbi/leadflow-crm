<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One go of a custom agent: what started it, what it did, and why it did not when it did not. */
class CustomAgentRun extends Model
{
    use BelongsToTenant, HasUuid;

    public const UPDATED_AT = null;

    protected $fillable = ['custom_agent_id', 'trigger', 'started_by', 'outcome', 'reason', 'mode', 'engine', 'findings', 'proposals', 'tools_used', 'digest', 'note', 'proposal_ids'];

    protected function casts(): array
    {
        return ['tools_used' => 'array', 'proposal_ids' => 'array', 'created_at' => 'datetime'];
    }
}
