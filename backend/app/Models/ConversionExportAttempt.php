<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One try to tell an ad platform about one outcome, and what it answered. Holds no identifier: the summary is the
 * redacted shape of what was sent, the excerpt is the platform's own words with anything token-like masked.
 */
class ConversionExportAttempt extends Model
{
    use BelongsToTenant;

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const ERROR = 'error';

    public const BLOCKED = 'blocked';

    public $timestamps = false;

    protected $fillable = [
        'conversion_export_id', 'event_id', 'platform', 'outcome', 'http_status', 'reason',
        'response_excerpt', 'summary', 'attempted_at', 'created_at',
    ];

    protected function casts(): array
    {
        return ['summary' => 'array', 'attempted_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function export()
    {
        return $this->belongsTo(ConversionExport::class, 'conversion_export_id');
    }
}
