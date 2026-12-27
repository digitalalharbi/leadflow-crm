<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One day of one campaign, split by country, placement, device or video. Absent figures are null, never 0. */
class AdBreakdownSnapshot extends Model
{
    use BelongsToTenant;

    public const DIMENSIONS = ['geo', 'placement', 'device', 'video'];

    protected $fillable = [
        'ad_account_id', 'campaign_id', 'platform', 'campaign_external_id', 'date', 'dimension', 'dimension_value',
        'spend_minor', 'impressions', 'clicks', 'leads', 'video_views', 'video_completed', 'currency',
    ];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
