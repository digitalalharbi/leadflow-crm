<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Which saved message answers on which channel, for one workspace. */
class InboxAutoReplySetting extends Model
{
    use BelongsToTenant;

    protected $table = 'inbox_auto_reply_settings';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'rules' => 'array',
            'respect_quiet_hours' => 'boolean',
        ];
    }
}
