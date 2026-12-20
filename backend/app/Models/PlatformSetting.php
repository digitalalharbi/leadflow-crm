<?php

namespace App\Models;

use App\Domain\Platform\PlatformSettings;
use Illuminate\Database\Eloquent\Model;

/**
 * One platform setting set from the console. Not tenant-scoped on purpose: it belongs to the installation, and only the
 * platform owner's routes ever reach it.
 */
class PlatformSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected $hidden = ['value'];

    protected static function booted(): void
    {
        // Any write through the model drops the cached copy, so a row never outlives its change.
        static::saved(fn () => PlatformSettings::forgetCached());
        static::deleted(fn () => PlatformSettings::forgetCached());
    }

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}
