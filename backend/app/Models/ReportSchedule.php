<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** A report that sends itself: how often, to whom, and when it last did. */
class ReportSchedule extends Model
{
    use BelongsToTenant, HasUuid;

    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];

    protected $fillable = ['report_share_id', 'frequency', 'weekday', 'month_day', 'send_hour', 'recipients', 'message', 'attach', 'enabled', 'next_run_at', 'last_run_at', 'last_status', 'created_by', 'approved_recipients'];

    protected function casts(): array
    {
        return ['recipients' => 'array', 'approved_recipients' => 'array', 'enabled' => 'boolean', 'weekday' => 'integer', 'month_day' => 'integer', 'send_hour' => 'integer', 'next_run_at' => 'datetime', 'last_run_at' => 'datetime'];
    }

    /** Addresses that belong to an active person of this workspace. @return list<string> */
    public function memberRecipients(): array
    {
        $members = User::withoutGlobalScopes()->where('tenant_id', $this->tenant_id)->where('is_active', true)
            ->whereIn(DB::raw('lower(email)'), array_map('strtolower', (array) $this->recipients))->pluck('email')->map(fn ($e) => strtolower($e))->all();

        return array_values(array_filter((array) $this->recipients, fn ($a) => in_array(strtolower($a), $members, true)));
    }

    /** Outside the workspace and not yet approved by a person in it: nothing is sent to these. @return list<string> */
    public function pendingRecipients(): array
    {
        $okay = array_merge($this->memberRecipients(), array_map('strtolower', (array) $this->approved_recipients));

        return array_values(array_filter((array) $this->recipients, fn ($a) => ! in_array(strtolower($a), $okay, true)));
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(ReportShare::class, 'report_share_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
