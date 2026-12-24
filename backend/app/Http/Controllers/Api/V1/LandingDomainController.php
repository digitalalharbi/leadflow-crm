<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\Domains\CustomDomains;
use App\Http\Controllers\Controller;
use App\Models\LandingDomain;
use App\Models\LandingForm;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Custom domains for landing pages: the claim, the DNS proof, and the honest state — nothing else.
 *
 * A verified domain proves ownership of a NAME. Serving a page on it and its certificate are an external step the product does not
 * have, so every domain says `service: BLOCKED_EXTERNAL`; the default `/p/<slug>` address is what works today.
 */
class LandingDomainController extends Controller
{
    private const CHECK_GAP_SECONDS = 15;

    private const MAX_OPEN = 20;

    public function __construct(private CustomDomains $domains, private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', LandingDomain::class);

        $form = $request->query('form');
        abort_if($form !== null && ! preg_match('/^[0-9a-f-]{36}$/i', (string) $form), 404);

        $rows = LandingDomain::query()->with('form:id,uuid,name')
            ->when($form, fn ($q, $uuid) => $q->whereIn('landing_form_id', LandingForm::where('uuid', $uuid)->select('id')))
            ->orderByDesc('id')->limit(100)->get();

        return ApiResponse::success(['domains' => $rows->map(fn (LandingDomain $d) => $this->shape($d))->values()]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', LandingDomain::class);

        $data = $request->validate(['hostname' => ['required', 'string', 'max:300'], 'form_id' => ['nullable', 'uuid']]);
        $n = CustomDomains::normalize($data['hostname']);

        if ($n['hostname'] === null) {
            throw ValidationException::withMessages(['hostname' => [$n['problem'] ?? 'invalid']]);
        }

        $formId = null;

        if (! empty($data['form_id'])) {
            // Looked up under the tenant scope: another workspace's page is simply not found.
            $form = LandingForm::where('uuid', $data['form_id'])->firstOrFail();
            $this->authorize('update', $form);
            $formId = $form->id;
        }

        abort_if(LandingDomain::count() >= self::MAX_OPEN, 422, 'Too many domains.');
        throw_if(LandingDomain::where('hostname', $n['hostname'])->exists(), ValidationException::withMessages(['hostname' => ['exists']]));

        $domain = $this->domains->claim($n['hostname'], $formId, $request->user()->id);
        $this->audit->log('landing_domain.claimed', $request->user(), $domain, ['after' => ['hostname' => $domain->hostname, 'form' => $formId]]);

        return ApiResponse::created(['domain' => $this->shape($domain->load('form:id,uuid,name'))]);
    }

    public function verify(Request $request, string $uuid)
    {
        $domain = LandingDomain::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $domain);

        // DNS is asked at most once every few seconds per name: a button held down is not a way to hammer a resolver.
        abort_unless(Cache::add('landing-domain-check:'.$domain->id, 1, self::CHECK_GAP_SECONDS), 429, 'Wait a moment.');

        $before = $domain->status;
        $out = $this->domains->check($domain);

        if ($out['domain']->status !== $before) {
            $this->audit->log('landing_domain.'.$out['domain']->status, $request->user(), $out['domain'], ['before' => $before, 'after' => $out['domain']->status]);
        }

        return ApiResponse::success(['domain' => $this->shape($out['domain']->load('form:id,uuid,name')), 'result' => $out['result']]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $domain = LandingDomain::where('uuid', $uuid)->firstOrFail();
        $this->authorize('delete', $domain);

        $this->audit->log('landing_domain.removed', $request->user(), $domain, ['before' => ['hostname' => $domain->hostname, 'status' => $domain->status]]);
        $domain->delete();

        return ApiResponse::success(['removed' => true]);
    }

    /** @return array<string,mixed> */
    private function shape(LandingDomain $d): array
    {
        return [
            'id' => $d->uuid, 'hostname' => $d->hostname, 'status' => $d->status,
            // What to publish at the registrar. The token proves control of the name; it is not a credential.
            'record' => ['type' => 'TXT', 'name' => $d->recordName(), 'value' => $d->recordValue()],
            'verified_at' => $d->verified_at?->toIso8601String(), 'last_checked_at' => $d->last_checked_at?->toIso8601String(), 'last_result' => $d->last_result, 'checks' => (int) $d->check_count,
            // Serving and the certificate are outside the product: said so, never implied.
            'service' => CustomDomains::SERVICE,
            'form' => $d->form ? ['id' => $d->form->uuid, 'name' => $d->form->name] : null,
        ];
    }
}
