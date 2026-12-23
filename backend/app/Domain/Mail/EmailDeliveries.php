<?php

namespace App\Domain\Mail;

use App\Domain\Reports\ReportAttachment;
use App\Jobs\SendQueuedEmail;
use App\Models\EmailDelivery;
use App\Models\EmailDeliveryAttempt;
use App\Models\User;
use App\Support\Brand;
use Illuminate\Support\Facades\DB;

/**
 * The queue, the retries, the failure log and the delivery status of the product's own email.
 *
 * `queue()` writes the email down first (so there is always a record) and hands it to the queue; the
 * job calls `attempt()`, which asks the provider once, records the answer, and decides what happens
 * next: sent, logged, wait and try again on the backoff schedule, or failed for good. Asking to queue
 * the same message twice (same idempotency key) is one email; `attempt()` on a delivery that is not
 * waiting does nothing, so a duplicated job, a double click or two workers cannot send it twice.
 */
class EmailDeliveries
{
    public function __construct(private MailerRegistry $registry) {}

    /**
     * @param  array{kind?:string,subject_type?:?string,subject_id?:?int,created_by?:?int,attachment?:?array{share_id:int,format:string}}  $meta
     */
    public function queue(OutboundEmail $email, array $meta = [], ?User $by = null): EmailDelivery
    {
        $key = $email->idempotencyKey !== '' ? $email->idempotencyKey : null;

        if ($key !== null && ($existing = EmailDelivery::query()->where('idempotency_key', $key)->first())) {
            return $existing;
        }

        $delivery = EmailDelivery::create([
            'kind' => $meta['kind'] ?? 'report',
            'to_email' => $email->toEmail, 'to_name' => $email->toName, 'subject' => Brand::subject($email->subject), 'html' => $email->html, 'text' => $email->text,
            'provider' => $this->registry->current()->key(),
            'status' => EmailDelivery::QUEUED,
            'max_attempts' => count((array) config('leadflow_mail.backoff', [])) + 1,
            'subject_type' => $meta['subject_type'] ?? null, 'subject_id' => $meta['subject_id'] ?? null,
            'idempotency_key' => $key, 'created_by' => $by?->id ?? ($meta['created_by'] ?? null),
            'attachment' => $meta['attachment'] ?? null,
        ]);

        SendQueuedEmail::dispatch($delivery->id)->onQueue((string) config('leadflow_mail.queue', 'default'))->afterCommit();

        return $delivery;
    }

    /** RFC 2606 and 6761: names that are never anybody's mailbox. */
    public static function isReserved(string $address): bool
    {
        $domain = strtolower((string) substr(strrchr($address, '@') ?: '', 1));

        return (bool) preg_match('/(^|\.)(example\.(com|org|net)|test|invalid|example|localhost)$/', $domain);
    }

    /** One try. Safe to call twice: only a waiting delivery is attempted. */
    public function attempt(int $deliveryId): ?EmailDelivery
    {
        $delivery = DB::transaction(function () use ($deliveryId) {
            $row = EmailDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($row === null || $row->status !== EmailDelivery::QUEUED) {
                return null;
            }

            $row->update(['status' => EmailDelivery::SENDING]);

            return $row;
        });

        if ($delivery === null) {
            return null;
        }

        // An address on a domain reserved for testing can never receive mail: the provider refuses it every time,
        // and each refusal reads as a failure of ours. Written down, not sent.
        if (config('leadflow_mail.skip_reserved_domains') && self::isReserved($delivery->to_email)) {
            $delivery->update(['status' => EmailDelivery::LOGGED, 'last_error' => 'Not sent: the address is on a domain reserved for testing.', 'next_attempt_at' => null]);

            return $delivery->fresh();
        }

        // The provider that was chosen when it was queued; a delivery does not change door halfway.
        $provider = $this->registry->get($delivery->provider);
        $result = $provider->send($this->outbound($delivery));
        $n = $delivery->attempts + 1;

        EmailDeliveryAttempt::create([
            'tenant_id' => $delivery->tenant_id, 'email_delivery_id' => $delivery->id, 'attempt' => $n, 'provider' => $provider->key(),
            'ok' => $result->ok, 'retryable' => $result->retryable, 'error' => $result->error, 'provider_message_id' => $result->messageId, 'attempted_at' => now(),
        ]);

        if ($result->ok) {
            $delivery->update([
                'attempts' => $n, 'status' => $result->simulated ? EmailDelivery::LOGGED : EmailDelivery::SENT, 'provider_message_id' => $result->messageId,
                'last_error' => null, 'next_attempt_at' => null, 'sent_at' => now(),
            ]);

            return $delivery->fresh();
        }

        $backoff = (array) config('leadflow_mail.backoff', []);

        if ($result->retryable && $n < $delivery->max_attempts) {
            $wait = (int) ($backoff[$n - 1] ?? end($backoff) ?: 60);
            $delivery->update(['attempts' => $n, 'status' => EmailDelivery::QUEUED, 'last_error' => $result->error, 'next_attempt_at' => now()->addSeconds($wait)]);
            SendQueuedEmail::dispatch($delivery->id)->onQueue((string) config('leadflow_mail.queue', 'default'))->delay(now()->addSeconds($wait));

            return $delivery->fresh();
        }

        $delivery->update(['attempts' => $n, 'status' => EmailDelivery::FAILED, 'last_error' => $result->error, 'next_attempt_at' => null, 'failed_at' => now()]);

        return $delivery->fresh();
    }

    /**
     * A send whose worker stopped halfway (a deploy restarting the queue, a connection that never answered) is left
     * marked as sending, and nothing would ever look at it again. It is counted as a try that failed and put back in
     * line while it has tries left. The mail may have left before the worker stopped, so this can send one email
     * twice: a manager's alert arriving twice is the smaller harm than one that never arrives.
     */
    public function recoverStalled(int $minutes = 15): int
    {
        $recovered = 0;

        EmailDelivery::query()->where('status', EmailDelivery::SENDING)->where('updated_at', '<', now()->subMinutes($minutes))
            ->pluck('id')->each(function (int $id) use (&$recovered) {
                $delivery = DB::transaction(function () use ($id) {
                    $row = EmailDelivery::query()->whereKey($id)->lockForUpdate()->first();

                    if ($row === null || $row->status !== EmailDelivery::SENDING) {
                        return null;
                    }

                    $n = $row->attempts + 1;
                    $error = 'The worker stopped during the send.';
                    $again = $n < $row->max_attempts;

                    EmailDeliveryAttempt::create([
                        'tenant_id' => $row->tenant_id, 'email_delivery_id' => $row->id, 'attempt' => $n, 'provider' => $row->provider,
                        'ok' => false, 'retryable' => true, 'error' => $error, 'attempted_at' => now(),
                    ]);
                    $row->update($again
                        ? ['attempts' => $n, 'status' => EmailDelivery::QUEUED, 'last_error' => $error, 'next_attempt_at' => now()]
                        : ['attempts' => $n, 'status' => EmailDelivery::FAILED, 'last_error' => $error, 'next_attempt_at' => null, 'failed_at' => now()]);

                    return $again ? $row : false;
                });

                if ($delivery === null) {
                    return;
                }

                $recovered++;

                if ($delivery !== false) {
                    SendQueuedEmail::dispatch($delivery->id)->onQueue((string) config('leadflow_mail.queue', 'default'));
                }
            });

        return $recovered;
    }

    /** A person asks for a failed email to be tried again: a fresh run of attempts, on the provider in force now. */
    public function retry(EmailDelivery $delivery): EmailDelivery
    {
        if ($delivery->status !== EmailDelivery::FAILED) {
            return $delivery;
        }

        $delivery->update([
            'status' => EmailDelivery::QUEUED, 'provider' => $this->registry->current()->key(), 'attempts' => 0, 'last_error' => null, 'failed_at' => null,
            'max_attempts' => count((array) config('leadflow_mail.backoff', [])) + 1,
        ]);
        SendQueuedEmail::dispatch($delivery->id)->onQueue((string) config('leadflow_mail.queue', 'default'))->afterCommit();

        return $delivery->fresh();
    }

    private function outbound(EmailDelivery $d): OutboundEmail
    {
        return new OutboundEmail(
            $d->to_email, $d->to_name, Brand::subject((string) $d->subject), (string) $d->html, $d->text,
            (string) config('leadflow_mail.from.address'), (string) config('leadflow_mail.from.name'),
            // Stable across every attempt of this delivery.
            $d->uuid, ['kind' => $d->kind],
            replyTo: (string) config('leadflow_mail.reply_to'),
            attachments: is_array($d->attachment) ? ReportAttachment::build($d->attachment) : [],
        );
    }
}
