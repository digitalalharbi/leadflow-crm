<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageTemplateResource;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\Project;
use App\Services\Email\LeadEmailDraft;
use App\Services\Email\LeadEmailLayout;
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

        $template->update($data);

        return ApiResponse::success(['template' => new MessageTemplateResource($template->refresh()->load('project:id,uuid,name'))]);
    }

    /**
     * The email as a customer would get it, with a lead's own facts when one is named and sample ones otherwise.
     * Nothing is sent or stored.
     */
    public function preview(Request $request, LeadEmailDraft $drafts)
    {
        $this->authorize('create', MessageTemplate::class);
        $data = $this->draftInput($request);

        $lead = filled($data['lead_uuid'] ?? null) ? Lead::where('uuid', $data['lead_uuid'])->firstOrFail() : null;

        return ApiResponse::success($drafts->render($data, $lead, $request->user()));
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
