<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integrations\MetaOAuth;
use App\Domain\Integrations\RejectedDeliveries;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessMetaLeadgen;
use Illuminate\Http\Request;

/**
 * Meta's lead notifications. One callback for the whole app — Meta allows one — so nothing in the
 * URL says whose lead it is; the Page id inside the (signed) body does.
 *
 * The per-workspace webhook endpoints cannot serve Meta: they authenticate with a shared secret
 * in a header, and Meta cannot send one. It signs the body instead.
 */
class MetaLeadgenController extends Controller
{
    /** More changes than this in one delivery is not how Meta batches. */
    private const MAX_CHANGES = 100;

    public function __construct(private readonly MetaOAuth $oauth, private readonly RejectedDeliveries $rejected) {}

    /** Meta's subscription handshake. */
    public function verify(Request $request)
    {
        $expected = config('integrations.meta.verify_token');

        if (filled($expected)
            && $request->query('hub_mode') === 'subscribe'
            && hash_equals((string) $expected, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Verification failed.', 403);
    }

    public function receive(Request $request)
    {
        $raw = $request->getContent();

        if (strlen($raw) > (int) config('integrations.webhooks.max_body_bytes')) {
            return response('Payload too large.', 413);
        }

        // Checked against the raw bytes, before anything in the body is believed.
        if (! $this->oauth->verifyDelivery($raw, $request->header('X-Hub-Signature-256'))) {
            // Counted for the workspace that owns the named Page, if exactly one does; otherwise nothing is written.
            if (($integration = $this->rejected->forMetaBody($raw)) !== null) {
                $this->rejected->note($integration);
            }

            return response('Invalid signature.', 403);
        }

        $body = json_decode($raw, true);

        if (! is_array($body) || ($body['object'] ?? null) !== 'page') {
            // Signed, but not ours to act on. 200 so Meta does not keep retrying it.
            return response('EVENT_RECEIVED', 200);
        }

        $count = 0;

        foreach ((array) ($body['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (++$count > self::MAX_CHANGES) {
                    break 2;
                }

                if (($change['field'] ?? null) !== 'leadgen') {
                    continue;
                }

                $value = (array) ($change['value'] ?? []);
                $page = (string) ($value['page_id'] ?? $entry['id'] ?? '');
                $lead = (string) ($value['leadgen_id'] ?? '');

                if ($page === '' || $lead === '') {
                    continue;
                }

                ProcessMetaLeadgen::dispatch($page, $lead, isset($value['form_id']) ? (string) $value['form_id'] : null);
            }
        }

        return response('EVENT_RECEIVED', 200);
    }
}
