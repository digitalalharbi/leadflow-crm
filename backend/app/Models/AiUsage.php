<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One workspace's use of the platform's AI key in one month. Counts only: no prompt or answer is kept. */
class AiUsage extends Model
{
    use BelongsToTenant;

    protected $table = 'ai_usage';

    protected $fillable = ['month', 'calls', 'input_tokens', 'output_tokens'];
}
