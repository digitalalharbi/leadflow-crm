<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\External\ExternalFormKeys;
use App\Domain\Tracking\Forms\LandingPages;
use App\Domain\Tracking\Forms\LandingSubmission;
use App\Http\Controllers\Controller;
use App\Models\FormPublicKey;
use App\Models\LandingForm;
use App\Models\TrackingLink;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * A form that sits on the customer's own website, handing its answers to the workspace's form.
 *
 *   POST /public/external/{key}/submit    from the visitor's browser (the SDK or the site's own script): the `Origin` must be one the key lists
 *   POST /public/external/{key}/webhook   from the customer's own server: signed, no browser involved
 *
 * Both end in the same place the hosted page does — LandingSubmission — so the project, the source, the validation of every
 * answer, the duplicate rule and the lead are the SERVER'S, never the caller's. Success is what the server says after it kept the
 * lead; a script that "thinks" it sent one proves nothing. Any refusal on the key itself is one answer, so a key cannot be probed.
 */
class ExternalFormController extends Controller
{
    public function __construct(private ExternalFormKeys $keys, private LandingPages $pages, private LandingSubmission $submission, private TenantContext $context) {}

    public function submit(Request $request, string $key): JsonResponse
    {
        $held = $this->keys->resolve($key);

        if ($held === null) {
            return $this->refuse(404, 'not_found');
        }

        if (! ExternalFormKeys::originAllowed($held['key'], $request->headers->get('Origin'))) {
            $this->count($held['key'], 'refused_count');

            return $this->refuse(403, 'origin_not_allowed');
        }

        return $this->take($request, $held, $request->all(), $request->headers->get('Origin'));
    }

    public function webhook(Request $request, string $key): JsonResponse
    {
        $held = $this->keys->resolve($key);

        if ($held === null) {
            return $this->refuse(404, 'not_found');
        }

        // The signature is over the bytes that arrived, so it is checked before anything is parsed.
        if (! $this->keys->signatureValid($held['key'], $request->headers->get('X-Mohtam-Signature'), (string) $request->getContent())) {
            $this->count($held['key'], 'refused_count');

            return $this->refuse(401, 'bad_signature');
        }

        $body = json_decode((string) $request->getContent(), true);

        if (! is_array($body)) {
            return $this->refuse(422, 'invalid_body');
        }

        return $this->take($request, $held, $body, null);
    }

    /**
     * The small script a customer's own page embeds:
     *   <script src=".../api/v1/public/external/sdk.js" data-key="mtpk_…" defer></script>
     *   <form data-mohtam-form> … name="…" fields … </form>      or      Mohtam.submit({ name: '…', phone: '…' }, { consent: true })
     *
     * It carries the visit's own context (UTM, click ids) and ONE submission id until the server answers, so a retry after a dropped
     * connection is the same submission. It claims nothing: the thank-you shows only what the server said.
     */
    public function sdk()
    {
        $js = <<<'JS'
(function () {
  var s = document.currentScript; var KEY = s && s.getAttribute('data-key'); if (!KEY || !s.src) return;
  var URL_ = new URL(s.src).origin + '/api/v1/public/external/' + encodeURIComponent(KEY) + '/submit';
  var SID = 'mt_sub_' + KEY.slice(0, 9), VID = 'mt_vid';
  var qs = new URLSearchParams(location.search), click = {};
  ['gclid', 'fbclid', 'ttclid', 'sccid', 'msclkid', 'li_fat_id', 'twclid'].forEach(function (k) { if (qs.get(k)) click[k] = qs.get(k); });
  function uuid() { return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) { var r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 3 | 8)).toString(16); }); }
  function get(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
  function put(k, v) { try { v === null ? sessionStorage.removeItem(k) : sessionStorage.setItem(k, v); } catch (e) {} }
  function submit(answers, opts) {
    opts = opts || {};
    var id = get(SID); if (!id) { id = uuid(); put(SID, id); }
    var body = { submission_id: id, answers: answers || {}, consent: opts.consent === true, website: opts.website || undefined, url: location.href, referrer: document.referrer || undefined,
      visitor_id: get(VID) || undefined, utm_source: qs.get('utm_source') || undefined, utm_medium: qs.get('utm_medium') || undefined, utm_campaign: qs.get('utm_campaign') || undefined,
      utm_term: qs.get('utm_term') || undefined, utm_content: qs.get('utm_content') || undefined, click_ids: Object.keys(click).length ? click : undefined };
    return fetch(URL_, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().then(function (j) { return { status: r.status, json: j }; }); })
      .then(function (r) {
        if (r.status === 200 && r.json && r.json.success) { put(SID, null); if (window.dataLayer && r.json.data && r.json.data.datalayer) window.dataLayer.push(r.json.data.datalayer); return r.json.data; }
        var e = new Error('refused'); e.status = r.status; e.errors = (r.json && r.json.errors) || {}; throw e;
      });
  }
  window.Mohtam = { submit: submit };
  function bind(form) {
    if (form.__mt) return; form.__mt = true;
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var answers = {}, consent = false, website = '';
      new FormData(form).forEach(function (v, k) { if (k === 'consent') consent = !!v && v !== 'false' && v !== '0'; else if (k === 'website') website = String(v); else if (typeof v === 'string') answers[k] = v; });
      submit(answers, { consent: consent, website: website })
        .then(function (d) { form.dispatchEvent(new CustomEvent('mohtam:success', { bubbles: true, detail: d })); })
        .catch(function (e) { form.dispatchEvent(new CustomEvent('mohtam:error', { bubbles: true, detail: { status: e.status || 0, errors: e.errors || {} } })); });
    });
  }
  function scan() { Array.prototype.forEach.call(document.querySelectorAll('form[data-mohtam-form]'), bind); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
})();
JS;

        return response($js, 200, ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=300', 'Access-Control-Allow-Origin' => '*']);
    }

    /** @param  array{key:FormPublicKey, form:LandingForm}  $held */
    private function take(Request $request, array $held, array $body, ?string $origin): JsonResponse
    {
        $v = Validator::make($body, [
            // Ours are uuids; a customer's own system may bring its own id. It is how a retry is recognised.
            'submission_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,40}$/'],
            'answers' => ['required', 'array', 'max:60'],
            'consent' => ['nullable', 'boolean'],
            'website' => ['nullable', 'string', 'max:500'],
            'visitor_id' => ['nullable', 'string', 'max:40'],
            'session_id' => ['nullable', 'string', 'max:40'],
            'url' => ['nullable', 'string', 'max:2000'],
            'referrer' => ['nullable', 'string', 'max:2000'],
            'utm_source' => ['nullable', 'string', 'max:255'],
            'utm_medium' => ['nullable', 'string', 'max:255'],
            'utm_campaign' => ['nullable', 'string', 'max:255'],
            'utm_term' => ['nullable', 'string', 'max:255'],
            'utm_content' => ['nullable', 'string', 'max:255'],
            'click_ids' => ['nullable', 'array', 'max:12'],
        ]);

        if ($v->fails()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Invalid submission.', 'errors' => $v->errors()], 422);
        }

        $in = $v->validated();
        $in['consent'] = filter_var($body['consent'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $in['url'] = $in['url'] ?? $origin;

        $page = $this->pages->resolve($this->tokenOf($held['form']->default_link_id));

        // The key's form is the page's form, in the key's workspace: anything else finds nothing.
        if ($page === null || $page['form']->id !== $held['key']->landing_form_id || $page['tenant']->id !== $held['key']->tenant_id) {
            return $this->refuse(404, 'not_found');
        }

        $result = $this->submission->handle($page['link'], $page['version'], $page['tenant'], $in, [
            'ip' => $request->ip(), 'user_agent' => $request->userAgent(), 'referer' => $origin, 'external' => $held['key']->uuid,
        ]);

        $this->count($held['key'], $result['status'] === 200 && ($result['body']['data']['duplicate'] ?? false) === false ? 'accepted_count' : null);

        return response()->json($result['body'] + ['data' => null], $result['status']);
    }

    private function tokenOf(int $linkId): string
    {
        return (string) $this->context->withoutScope(fn () => TrackingLink::withoutGlobalScopes()->whereKey($linkId)->value('token'));
    }

    private function count(FormPublicKey $key, ?string $column): void
    {
        $update = ['last_used_at' => now()];

        if ($column !== null) {
            $update[$column] = DB::raw($column.' + 1');
        }

        DB::table('form_public_keys')->where('id', $key->id)->update($update);
    }

    private function refuse(int $status, string $reason): JsonResponse
    {
        return response()->json(['success' => false, 'data' => null, 'message' => $reason, 'errors' => ['_key' => $reason]], $status);
    }
}
