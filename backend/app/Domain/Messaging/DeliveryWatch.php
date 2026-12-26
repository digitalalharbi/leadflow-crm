<?php

namespace App\Domain\Messaging;

use App\Domain\Notifications\AlertLedger;
use App\Domain\Notifications\ImportantAlerts;
use App\Models\LeadMessage;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells a workspace's managers that messages are failing, once per cause per channel per day.
 *
 * Only what a person can act on is announced: a company set-up gap alone is enough (one message that cannot leave is
 * a message that will never leave), a delivery problem needs a few failures before it is more than one wrong number.
 * A customer's opt-out is a choice and never an alert.
 */
class DeliveryWatch
{
    /** Failures of a delivery kind needed in the window before they are news. */
    public const DELIVERY_THRESHOLD = 3;

    public const WINDOW_HOURS = 24;

    private const REASONS = [
        'mail_credentials' => ['تسجيل دخول البريد مرفوض', 'the mail login is refused'],
        'whatsapp_not_connected' => ['واتساب غير مربوط', 'WhatsApp is not connected'],
        'no_project_files' => ['ما فيه ملفات للمشروع', 'the project has no files'],
        'template_not_approved' => ['القالب غير معتمد من ميتا', 'the template is not approved by Meta'],
        'window_closed' => ['انتهت نافذة الـ24 ساعة', 'the 24-hour window is closed'],
        'invalid_number' => ['رقم أو بريد غير صالح', 'an invalid number or address'],
        'rate_limited' => ['ضغط على المزود', 'the provider is rate limiting'],
        'provider_error' => ['خطأ من المزود', 'a provider error'],
        'other' => ['سبب غير مصنّف', 'an unclassified reason'],
    ];

    public static function channelName(string $channel, string $lang): string
    {
        return $channel === 'whatsapp' ? ($lang === 'en' ? 'WhatsApp' : 'واتساب') : ($lang === 'en' ? 'Email' : 'البريد');
    }

    public static function reasonName(string $group, string $lang): string
    {
        return (self::REASONS[$group] ?? self::REASONS['other'])[$lang === 'en' ? 1 : 0];
    }

    public function __construct(private readonly TenantContext $context) {}

    /** @return int alerts raised */
    public function run(): int
    {
        $raised = 0;

        $this->context->withoutScope(fn () => Tenant::where('is_active', true)->get())->each(function (Tenant $tenant) use (&$raised) {
            try {
                $raised += $this->context->withTenant($tenant, fn () => $this->forWorkspace($tenant));
            } catch (Throwable $e) {
                Log::warning('delivery_watch_failed', ['tenant' => $tenant->id, 'error' => $e->getMessage()]);
            }
        });

        return $raised;
    }

    /** Must run inside the workspace's context: the queries are scoped to it. */
    public function forWorkspace(Tenant $tenant): int
    {
        $raised = 0;

        foreach (['whatsapp', 'email'] as $channel) {
            $rows = LeadMessage::query()->outbound()->where('channel', $channel)->where('status', 'failed')
                ->whereNotIn('provider', ['mock', 'log'])
                ->where('failed_at', '>=', now()->subHours(self::WINDOW_HOURS))
                ->selectRaw(FailureReasons::sqlCase(['failure_code', 'failure_reason']).' as reason, count(*) as total')
                ->groupBy('reason')->get();

            $stillFailing = [];

            foreach ($rows as $row) {
                $kind = FailureReasons::kindOf($row->reason);
                $count = (int) $row->total;

                if ($kind === FailureReasons::CONSENT || ($kind !== FailureReasons::SETUP && $count < self::DELIVERY_THRESHOLD)) {
                    continue;
                }

                $stillFailing[(string) $row->reason] = true;

                if (ImportantAlerts::deliveryFailing($tenant->id, $channel, (string) $row->reason, $count)) {
                    $raised++;
                }
            }

            // A cause that no longer fails in the window is over: close it, so its return is news again.
            foreach (AlertLedger::openKeys("delivery:{$channel}:") as $key) {
                $group = substr($key, strlen("delivery:{$channel}:"));

                if (! isset($stillFailing[$group])) {
                    ImportantAlerts::deliveryRecovered($tenant->id, $channel, $group);
                }
            }
        }

        return $raised;
    }
}
