<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Messaging\EmailGallery;
use App\Domain\Messaging\TemplateLibrary;
use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageTemplateResource;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\Project;
use App\Services\AuditLogger;
use App\Services\Email\LeadEmailDraft;
use App\Services\Email\LeadEmailLayout;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WslaWhatsappProvider;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A workspace's saved messages. Reps read them; admins write them.
 */
class MessageTemplateController extends Controller
{
    public function index(Request $request)
    {
        // Every rep reads these; only a manager sees the deactivated ones.
        $includeInactive = $request->boolean('all')
            && $request->user()->can('viewInactive', MessageTemplate::class);

        $templates = MessageTemplate::query()
            ->with('project:id,uuid,name')
            ->when(! $includeInactive, fn ($q) => $q->active())
            // WhatsApp unless asked otherwise: this endpoint was WhatsApp's alone
            // for a long time, and a caller that never heard of email must not
            // start receiving email templates in its list.
            ->where('channel', $request->input('channel') === 'email' ? 'email' : 'whatsapp')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        // Which rules write with each message, so a switched-off or unapproved one is not a silent hole in a journey.
        $usedBy = [];
        foreach (AutomationRule::query()->get(['name', 'actions']) as $rule) {
            foreach ((array) $rule->actions as $action) {
                if (filled($action['template_uuid'] ?? null)) {
                    $usedBy[$action['template_uuid']][$rule->name] = true;
                }
            }
        }
        $templates->each(fn (MessageTemplate $t) => $t->setAttribute('used_by_rules', array_keys($usedBy[$t->uuid] ?? [])));

        return ApiResponse::success([
            'templates' => MessageTemplateResource::collection($templates),
            'variables' => MessageTemplate::VARIABLES,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', MessageTemplate::class);

        $data = $this->validated($request);

        $channel = ($data['channel'] ?? null) === 'email' ? MessageChannel::Email : MessageChannel::Whatsapp;
        unset($data['channel']);

        // A Meta twin written here has not been seen by Meta yet.
        if ($channel === MessageChannel::Whatsapp && filled($data['meta_template_name'] ?? null)) {
            $data += ['approval_status' => 'draft', 'approval_changed_at' => now()];
        }

        $template = MessageTemplate::create($data + ['channel' => $channel->value]);

        return ApiResponse::created(['template' => new MessageTemplateResource($template->load('project:id,uuid,name'))]);
    }

    public function update(Request $request, string $uuid)
    {
        $template = MessageTemplate::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $template);

        $data = $this->validated($request, $template);
        // A template does not change channel: its words were written for one.
        unset($data['channel']);

        // A different Meta name is a different template: what was approved under the old one proves nothing about it.
        if (array_key_exists('meta_template_name', $data) && $data['meta_template_name'] !== $template->meta_template_name) {
            $data += blank($data['meta_template_name'])
                ? ['approval_status' => null, 'approval_reason' => null, 'approval_changed_at' => null]
                : ['approval_status' => 'draft', 'approval_reason' => null, 'approval_changed_at' => now()];
        }

        // What the provider validated was a name and a language; either changing makes it unvalidated.
        if ((array_key_exists('meta_template_name', $data) && $data['meta_template_name'] !== $template->meta_template_name)
            || (array_key_exists('meta_language', $data) && $data['meta_language'] !== $template->meta_language)) {
            $data += ['provider_validation' => null, 'provider_validated_key' => null, 'provider_validated_at' => null];
        }

        $template->update($data);

        return ApiResponse::success(['template' => new MessageTemplateResource($template->refresh()->load('project:id,uuid,name'))]);
    }

    /** The ready-made messages by journey stage, each marked with whether this workspace already holds it. */
    public function library()
    {
        $this->authorize('viewInactive', MessageTemplate::class);

        $installed = MessageTemplate::query()->whereNotNull('library_key')->pluck('uuid', 'library_key');

        return ApiResponse::success([
            'stages' => TemplateLibrary::STAGES,
            'entries' => array_map(fn (array $entry) => [
                'key' => $entry['key'], 'stage' => $entry['stage'], 'channel' => $entry['channel'], 'name' => $entry['name'],
                'subject' => $entry['subject'], 'body' => $entry['body'], 'design' => $entry['design'],
                'installed_id' => $installed[$entry['key']] ?? null,
            ], TemplateLibrary::entries()),
        ]);
    }

    /** The branded email layouts, in Arabic and English, each marked with whether this workspace already holds it. */
    public function gallery()
    {
        $this->authorize('viewInactive', MessageTemplate::class);

        $installed = MessageTemplate::query()->whereNotNull('library_key')->pluck('uuid', 'library_key');

        return ApiResponse::success([
            'layouts' => EmailGallery::LAYOUTS,
            'entries' => array_map(fn (array $entry) => [
                'key' => $entry['key'], 'layout' => $entry['layout'], 'language' => $entry['language'], 'name' => $entry['name'],
                'subject' => $entry['subject'], 'body' => $entry['body'], 'design' => $entry['design'],
                'installed_id' => $installed[$entry['key']] ?? null,
            ], EmailGallery::entries()),
        ]);
    }

    /** Writes the chosen layouts into the workspace, switched off. */
    public function installGallery(Request $request, EmailGallery $gallery)
    {
        $this->authorize('create', MessageTemplate::class);

        $data = $request->validate(['keys' => ['required', 'array', 'min:1', 'max:30'], 'keys.*' => ['string', 'max:64']]);

        return ApiResponse::created(['installed' => $gallery->install($data['keys'])]);
    }

    /** Writes the chosen ready-made messages into the workspace, switched off. */
    public function install(Request $request, TemplateLibrary $library)
    {
        $this->authorize('create', MessageTemplate::class);

        $data = $request->validate([
            'keys' => ['required', 'array', 'min:1', 'max:30'],
            'keys.*' => ['string', 'max:64'],
        ]);

        $written = $library->install($data['keys']);

        return ApiResponse::created(['installed' => $written]);
    }

    /**
     * Where the Meta approval of this WhatsApp message stands. Recorded by a person who watched the outcome in Meta
     * or in the provider's console; only `approved` lets the message start a conversation outside the 24-hour window.
     */
    public function approval(Request $request, string $uuid)
    {
        $template = MessageTemplate::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $template);

        abort_unless(($template->channel?->value ?? $template->channel) === 'whatsapp', 422, 'Only a WhatsApp message has a Meta approval.');

        $data = $request->validate([
            'status' => ['required', Rule::in(MessageTemplate::APPROVAL)],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        if (in_array($data['status'], ['pending', 'approved'], true) && blank($template->meta_template_name)) {
            return ApiResponse::error('Register the Meta template name first.', null, 422);
        }

        // Through WSLA a template is approved for use only after WSLA itself has accepted its name and language, so the
        // team never marks approved something the provider would refuse. Other providers keep the manual record.
        if ($data['status'] === 'approved' && app(WhatsappManager::class)->usesWsla(app(WhatsappManager::class)->integration())
            && ($template->provider_validation !== 'validated' || $template->provider_validated_key !== $this->validationKey($template))) {
            return ApiResponse::error('Check this template with WSLA first: it has not confirmed this name and language.', null, 422);
        }

        if ($data['status'] === 'rejected' && blank($data['reason'] ?? null)) {
            return ApiResponse::error('Say why Meta refused it, so the next attempt can fix it.', null, 422);
        }

        $template->update([
            'approval_status' => $data['status'],
            'approval_reason' => $data['status'] === 'rejected' ? $data['reason'] : null,
            'approval_changed_at' => now(),
        ]);

        return ApiResponse::success(['template' => new MessageTemplateResource($template->refresh()->load('project:id,uuid,name'))]);
    }

    /**
     * Asks WSLA whether this template's Meta name and language are valid, and records what it said. A yes is recorded only
     * when WSLA said yes in a field we can read; "answered but unclear" is recorded as unproven and never unlocks approval.
     */
    public function validateWithProvider(Request $request, string $uuid)
    {
        $template = MessageTemplate::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $template);

        abort_unless(($template->channel?->value ?? $template->channel) === 'whatsapp', 422, 'Only a WhatsApp message has a Meta template.');

        $manager = app(WhatsappManager::class);
        $integration = $manager->integration();

        if (! $integration || ! $manager->usesWsla($integration)) {
            return ApiResponse::error('WSLA is not connected for this workspace.', null, 422);
        }

        if (blank($template->meta_template_name)) {
            return ApiResponse::error('Register the Meta template name first.', null, 422);
        }

        $result = app(WslaWhatsappProvider::class)->validateTemplate($integration, (string) $template->meta_template_name, (string) ($template->meta_language ?: 'ar'));

        if (! $result['ok']) {
            return ApiResponse::error($result['detail'], null, 422);
        }

        $template->update([
            'provider_validation' => $result['valid'] === true ? 'validated' : ($result['valid'] === false ? 'invalid' : 'unproven'),
            'provider_validated_key' => $this->validationKey($template),
            'provider_validated_at' => now(),
        ]);

        return ApiResponse::success([
            'validation' => $template->provider_validation,
            'proven' => $result['proven'],
            'detail' => $result['detail'],
            'template' => new MessageTemplateResource($template->refresh()->load('project:id,uuid,name')),
        ]);
    }

    private function validationKey(MessageTemplate $template): string
    {
        return $template->meta_template_name.'|'.($template->meta_language ?: 'ar');
    }

    /**
     * The email as a customer would get it, with a lead's own facts when one is named and sample ones otherwise.
     * Nothing is sent or stored.
     */
    public function preview(Request $request, LeadEmailDraft $drafts)
    {
        // A preview changes nothing and sends nothing: whoever reads the saved messages may see how a draft reads.
        // Naming a lead fills the draft with that lead's facts, so it is allowed only for a lead this person may see.
        $this->authorize('viewAny', MessageTemplate::class);
        $data = $this->draftInput($request);

        $lead = filled($data['lead_uuid'] ?? null) ? Lead::where('uuid', $data['lead_uuid'])->firstOrFail() : null;
        if ($lead) {
            // A lead's name and facts fill the draft: that needs the right to see leads, not only the studio's.
            abort_unless(Permissions::has($request->user(), 'leads.view'), 403);
            $this->authorize('view', $lead);
        }

        return ApiResponse::success($drafts->render($data, $lead, $request->user()));
    }

    /** The WhatsApp message as it will read, through the same renderer that fills it for a customer. Nothing is sent. */
    public function previewText(Request $request, LeadEmailDraft $drafts)
    {
        $this->authorize('viewAny', MessageTemplate::class);
        $data = $request->validate(['body' => ['required', 'string', 'max:'.config('services.whatsapp.max_body_length')], 'lead_uuid' => ['nullable', 'uuid']]);
        $lead = filled($data['lead_uuid'] ?? null) ? Lead::where('uuid', $data['lead_uuid'])->firstOrFail() : null;
        if ($lead) {
            // A lead's name and facts fill the draft: that needs the right to see leads, not only the studio's.
            abort_unless(Permissions::has($request->user(), 'leads.view'), 403);
            $this->authorize('view', $lead);
        }

        return ApiResponse::success(['body' => $drafts->renderText($data['body'], $lead, $request->user())]);
    }

    /** Sends the draft to the person asking and to nobody else, so it can be read in a real inbox first. */
    public function test(Request $request, LeadEmailDraft $drafts)
    {
        $this->authorize('create', MessageTemplate::class);
        $data = $this->draftInput($request);
        $error = $drafts->sendTest($data, $request->user());

        return $error === null
            ? ApiResponse::success(['sent_to' => $request->user()->email])
            : ApiResponse::error($error, null, 422);
    }

    /** @return array<string,mixed> */
    private function draftInput(Request $request): array
    {
        return $request->validate([
            'subject' => ['required', 'string', 'max:250'],
            'body' => ['required', 'string', 'max:20000'],
            'lead_uuid' => ['nullable', 'uuid'],
        ] + self::designRules());
    }

    /** @return array<string,array<int,mixed>> */
    private static function designRules(): array
    {
        return [
            'design' => ['sometimes', 'nullable', 'array'],
            'design.accent' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'design.heading' => ['nullable', 'string', 'max:160'],
            'design.button_label' => ['nullable', 'string', 'max:60'],
            'design.button_url' => ['nullable', 'url:http,https', 'max:500'],
            'design.show_logo' => ['nullable', 'boolean'],
            // Extra parts under the text, in the order the writer arranged them.
            'design.blocks' => ['nullable', 'array', 'max:12'],
            'design.blocks.*.type' => ['required', 'in:'.implode(',', LeadEmailLayout::BLOCKS)],
            'design.blocks.*.text' => ['nullable', 'string', 'max:2000'],
            'design.blocks.*.url' => ['nullable', 'url:http,https', 'max:500'],
        ];
    }

    public function destroy(Request $request, string $uuid)
    {
        $template = MessageTemplate::where('uuid', $uuid)->firstOrFail();
        $this->authorize('delete', $template);

        $template->delete();
        app(AuditLogger::class)->log('message_template.deleted', $request->user(), $template, ['before' => ['name' => $template->name]]);

        return ApiResponse::noContent();
    }

    private function validated(Request $request, ?MessageTemplate $existing = null): array
    {
        $data = $request->validate([
            'name' => [
                $existing ? 'sometimes' : 'required', 'string', 'max:120',
                Rule::unique('message_templates', 'name')
                    ->where('tenant_id', $existing?->tenant_id ?? app(TenantContext::class)->id())
                    ->ignore($existing?->id),
            ],
            'body' => [$existing ? 'sometimes' : 'required', 'string', 'max:'.config('services.whatsapp.max_body_length')],
            'is_active' => ['nullable', 'boolean'],
            'channel' => ['sometimes', Rule::in(['whatsapp', 'email'])],
            'subject' => ['sometimes', 'nullable', 'string', 'max:250'],

            /*
             * The Meta-approved twin of this message.
             *
             * Meta's template names are lower-case letters, digits and
             * underscores and nothing else — a name with a space or a capital
             * is a template that does not exist, and the failure arrives as a
             * bare error code on the first real send. Refused here, at the
             * point it is typed.
             */
            'meta_template_name' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'meta_language' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            // The lead fields that fill {{1}}, {{2}}, … in order. A closed list,
            // so a template cannot ask for a value the renderer cannot supply.
            'meta_parameters' => ['sometimes', 'nullable', 'array', 'max:10'],
            'meta_parameters.*' => ['string', Rule::in(MessageTemplate::VARIABLES)],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],

            /*
             * Who this message is for. A journey asks for "the welcome" and is
             * given the one written for the lead's project, language, stage and
             * kind of buyer — so these narrow, and leaving one empty means
             * "anyone". The project is checked inside the workspace.
             */
            'purpose' => ['sometimes', 'nullable', Rule::in(MessageTemplate::PURPOSES)],
            'project_id' => ['sometimes', 'nullable', 'uuid'],
            'language' => ['sometimes', 'nullable', Rule::in(['ar', 'en', 'ur', 'hi', 'fr'])],
            'stage' => ['sometimes', 'nullable', Rule::in(LeadStatus::values())],
            'audience' => ['sometimes', 'nullable', Rule::in(MessageTemplate::AUDIENCES)],
        ] + self::designRules());

        if (array_key_exists('project_id', $data)) {
            $data['project_id'] = $data['project_id'] === null
                ? null
                : Project::where('uuid', $data['project_id'])->firstOrFail()->id;
        }

        return $data;
    }
}
