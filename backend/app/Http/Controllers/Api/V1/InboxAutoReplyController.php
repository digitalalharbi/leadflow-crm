<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inbox\AutoReplies;
use App\Domain\Sla\BusinessHours;
use App\Http\Controllers\Controller;
use App\Models\InboxAutoReply;
use App\Models\InboxAutoReplySetting;
use App\Models\MessageTemplate;
use App\Models\TenantSetting;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * The workspace's auto-replies: when the team is in, and which saved message answers first contact and
 * out-of-hours messages on each channel. Only an admin changes it — it decides what a customer is told without a
 * person — and every change is on the audit trail.
 */
class InboxAutoReplyController extends Controller
{
    public function __construct(private AutoReplies $replies, private AuditLogger $audit) {}

    public function show(Request $request)
    {
        $this->authorize('view', $request->user()->tenant);

        return ApiResponse::success($this->present());
    }

    public function update(Request $request)
    {
        $this->authorize('update', $request->user()->tenant);

        $data = $request->validate([
            'respect_quiet_hours' => ['sometimes', 'boolean'],
            'rules' => ['sometimes', 'array'],
            'rules.*' => ['array'],
            'rules.*.*' => ['array'],
            'rules.*.*.enabled' => ['sometimes', 'boolean'],
            'rules.*.*.template_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $current = $this->replies->settings();
        $rules = $current['rules'];

        foreach ((array) ($data['rules'] ?? []) as $kind => $channels) {
            abort_unless(in_array($kind, AutoReplies::KINDS, true), 422, 'Unknown auto-reply.');

            foreach ($channels as $channel => $rule) {
                abort_unless(in_array($channel, AutoReplies::CHANNELS, true), 422, 'Unknown channel.');

                if (array_key_exists('template_id', $rule)) {
                    // Resolved under the workspace scope: another workspace's message is not found, even by its uuid.
                    $template = $rule['template_id'] === null ? null : MessageTemplate::query()->active()
                        ->where('uuid', $rule['template_id'])->where('channel', $channel)->first();

                    abort_if($rule['template_id'] !== null && ! $template, 422, 'That message is not available for this channel.');
                    $rules[$kind][$channel]['template_id'] = $template?->id;
                }

                if (array_key_exists('enabled', $rule)) {
                    $rules[$kind][$channel]['enabled'] = (bool) $rule['enabled'];
                }

                abort_if($rules[$kind][$channel]['enabled'] && ! $rules[$kind][$channel]['template_id'], 422, 'Choose a message before turning this on.');
            }
        }

        $row = InboxAutoReplySetting::query()->firstOrNew([]);
        $row->forceFill([
            'respect_quiet_hours' => $data['respect_quiet_hours'] ?? $current['respect_quiet_hours'],
            'rules' => $rules,
            'updated_by' => $request->user()->id,
        ])->save();

        $this->audit->log('inbox.auto_replies_changed', $request->user(), $row, ['before' => $current, 'after' => $this->replies->settings()]);

        return ApiResponse::success($this->present());
    }

    /** @return array<string,mixed> */
    private function present(): array
    {
        $settings = $this->replies->settings();
        $ids = collect($settings['rules'])->flatten(1)->pluck('template_id')->filter()->unique()->all();
        $templates = MessageTemplate::query()->whereIn('id', $ids)->get()->keyBy('id');

        $rules = [];
        foreach ($settings['rules'] as $kind => $channels) {
            foreach ($channels as $channel => $rule) {
                $template = $rule['template_id'] ? $templates->get($rule['template_id']) : null;
                $rules[$kind][$channel] = ['enabled' => $rule['enabled'], 'template_id' => $template?->uuid, 'template_name' => $template?->name];
            }
        }

        $tenant = TenantSetting::query()->first();
        $since = now()->subDays(7);
        $counts = InboxAutoReply::query()->where('created_at', '>=', $since)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'respect_quiet_hours' => $settings['respect_quiet_hours'],
            'rules' => $rules,
            // The workspace's own working hours (set in Settings); unset means always open, so no out-of-hours reply.
            'working_hours' => [
                'configured' => ! BusinessHours::for($tenant)->alwaysOpen(),
                'days' => $tenant?->work_days,
                'start' => $tenant?->work_starts_at ? substr((string) $tenant->work_starts_at, 0, 5) : null,
                'end' => $tenant?->work_ends_at ? substr((string) $tenant->work_ends_at, 0, 5) : null,
            ],
            'quiet_hours' => [
                'enabled' => (bool) $tenant?->quiet_hours_enabled,
                'start' => $tenant?->quiet_hours_start ?? '21:00',
                'end' => $tenant?->quiet_hours_end ?? '08:00',
            ],
            // What it did in the last week; a status with nothing is absent, never a zero made up.
            'last_7_days' => [
                'sent' => $counts[InboxAutoReply::SENT] ?? null,
                'waiting' => $counts[InboxAutoReply::PENDING] ?? null,
                'stopped' => $counts[InboxAutoReply::STOPPED] ?? null,
                'skipped' => $counts[InboxAutoReply::SKIPPED] ?? null,
            ],
        ];
    }
}
