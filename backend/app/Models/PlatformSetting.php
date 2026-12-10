<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One platform setting set from the console. Not tenant-scoped on purpose: it belongs to the installation, and only the
 * platform owner's routes ever reach it.
 */
class PlatformSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}
