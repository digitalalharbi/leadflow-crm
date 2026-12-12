<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** One thing a person wants the assistant to keep in mind when talking with them. */
class AgentMemory extends Model
{
    use BelongsToTenant, HasUuid;

    public const LIMIT = 30;

    protected $fillable = ['user_id', 'body'];
}
