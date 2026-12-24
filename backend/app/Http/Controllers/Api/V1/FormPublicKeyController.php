<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\External\ExternalFormKeys;
use App\Http\Controllers\Controller;
use App\Models\FormPublicKey;
use App\Models\LandingForm;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The keys of a form that sits on the customer's own website. A manager's call, like the form itself: a key is a way for
 * somebody else's page to put a customer into this workspace.
 *
 * What is made here is shown ONCE (the public key and the signing secret). After that only the first characters of the key are
 * known, never the secret.
 */
class FormPublicKeyController extends Controller
{
    public function __construct(private ExternalFormKeys $keys, private AuditLogger $audit) {}

    public function index(string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $form);

        return ApiResponse::success(['keys' => FormPublicKey::where('landing_form_id', $form->id)->orderByDesc('id')->get()->map(fn (FormPublicKey $k) => $this->shape($k))->values()]);
    }

    public function store(Request $request, string $uuid)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);

        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'origins' => ['nullable', 'array', 'max:50'], 'origins.*' => ['string', 'max:255']]);
        $origins = $this->origins($data['origins'] ?? []);

        abort_if(FormPublicKey::where('landing_form_id', $form->id)->whereNull('revoked_at')->count() >= 10, 422, 'Too many keys on this form.');

        $made = $this->keys->issue($form, $data['name'], $origins, $request->user());
        $this->audit->log('form_public_key.created', $request->user(), $made['key'], ['after' => ['form' => $form->uuid, 'name' => $made['key']->name, 'origins' => $origins, 'prefix' => $made['key']->key_prefix]]);

        // The only response that ever carries them.
        return ApiResponse::created(['key' => $this->shape($made['key']), 'public_key' => $made['public_key'], 'signing_secret' => $made['signing_secret']]);
    }

    public function update(Request $request, string $uuid, string $key)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);
        $held = FormPublicKey::where('landing_form_id', $form->id)->where('uuid', $key)->firstOrFail();

        $data = $request->validate(['name' => ['nullable', 'string', 'max:120'], 'origins' => ['nullable', 'array', 'max:50'], 'origins.*' => ['string', 'max:255']]);
        $before = ['name' => $held->name, 'origins' => $held->allowed_origins];

        $held->update(array_filter(['name' => $data['name'] ?? null]) + (array_key_exists('origins', $data) ? ['allowed_origins' => $this->origins($data['origins'] ?? [])] : []));
        $this->audit->log('form_public_key.updated', $request->user(), $held, ['before' => $before, 'after' => ['name' => $held->name, 'origins' => $held->allowed_origins]]);

        return ApiResponse::success(['key' => $this->shape($held)]);
    }

    /** Revoking is the end of a key: its page is refused from the next request, and the row stays for the record. */
    public function destroy(Request $request, string $uuid, string $key)
    {
        $form = LandingForm::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $form);
        $held = FormPublicKey::where('landing_form_id', $form->id)->where('uuid', $key)->firstOrFail();

        $held->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
        $this->audit->log('form_public_key.revoked', $request->user(), $held, ['before' => ['name' => $held->name, 'prefix' => $held->key_prefix]]);

        return ApiResponse::success(['key' => $this->shape($held)]);
    }

    /** @param  list<string>  $given @return list<string> */
    private function origins(array $given): array
    {
        $n = ExternalFormKeys::normalizeOrigins($given);

        if ($n['errors'] !== []) {
            throw ValidationException::withMessages(['origins' => array_map(fn ($o) => 'invalid:'.$o, $n['errors'])]);
        }

        return $n['origins'];
    }

    /** @return array<string,mixed> */
    private function shape(FormPublicKey $k): array
    {
        return [
            'id' => $k->uuid, 'name' => $k->name, 'prefix' => $k->key_prefix, 'origins' => $k->allowed_origins ?? [], 'status' => $k->isActive() ? 'active' : 'revoked',
            'last_used_at' => $k->last_used_at?->toIso8601String(), 'accepted' => (int) $k->accepted_count, 'refused' => (int) $k->refused_count,
            'created_at' => $k->created_at?->toIso8601String(), 'revoked_at' => $k->revoked_at?->toIso8601String(),
        ];
    }
}
