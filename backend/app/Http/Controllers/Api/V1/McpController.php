<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Actions\ActionGateway;
use App\Domain\Automation\ActionLog;
use App\Domain\Mcp\AppAccess;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforcePermissions;
use App\Http\Middleware\HideRestrictedFields;
use App\Models\ActionProposal;
use App\Models\ApiKey;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\MessageTemplate;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Leads\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * A Model Context Protocol server (JSON-RPC 2.0) so an AI client can work with a company's data.
 *
 * It adds no way in: the door is the company's own API key (AuthenticateApiKey), which fixes the tenant and carries its
 * scopes. Each tool names the scope it needs, `tools/list` offers only the tools the key may call, and `tools/call`
 * checks again. Every query runs under the key's tenant context, so another company's id is "not found". No tool sends
 * to a customer or deletes. The `app:` scopes act as the person who issued the key, through the app's own routes (see
 * AppAccess), and every change is written to the audit log under that person.
 */
class McpController extends Controller
{
    private const PROTOCOL = '2025-03-26';

    /** tool => [scope, description, input schema properties] */
    private const TOOLS = [
        'list_leads' => ['leads:read', 'List recent leads, newest first. Optional status filter.', [
            'status' => ['type' => 'string', 'description' => 'A lead status such as new, contacted, qualified, won, lost.'],
            'limit' => ['type' => 'integer', 'description' => 'How many, 1 to 50 (default 20).'],
        ]],
        'get_lead' => ['leads:read', 'One lead by id.', [
            'id' => ['type' => 'string', 'description' => 'The lead id.'],
        ]],
        'count_leads_by_status' => ['leads:read', 'How many leads are in each status.', []],
        'list_projects' => ['projects:read', 'The company\'s projects.', []],
        'leads_report' => ['leads:read', 'Leads that arrived in a period: totals, and counts by status and by source.', [
            'days' => ['type' => 'integer', 'description' => 'How many days back, 1 to 365 (default 30).'],
        ]],
        'add_lead_note' => ['notes:write', 'Add a note to a lead. Nothing is sent to the customer.', [
            'id' => ['type' => 'string', 'description' => 'The lead id.'],
            'body' => ['type' => 'string', 'description' => 'The note, up to 2000 characters.'],
        ]],
        'create_follow_up_task' => ['tasks:write', 'Create a follow-up task on a lead for the person who owns it.', [
            'id' => ['type' => 'string', 'description' => 'The lead id.'],
            'title' => ['type' => 'string', 'description' => 'What to do, up to 190 characters.'],
            'due_in_hours' => ['type' => 'integer', 'description' => '1 to 720 (default 24).'],
        ]],
        'app_actions' => ['app:read', 'The paths app_read and app_change accept, for everything else in the app.', []],
        'app_read' => ['app:read', 'Read any screen of the app, with the permissions of the person who issued the key.', [
            'path' => ['type' => 'string', 'description' => 'A path from app_actions with ids filled in, e.g. reports/performance.'],
            'query' => ['type' => 'object', 'description' => 'Filters, as the screen would send them.'],
        ]],
        'app_change' => ['app:write', 'Create or change something, with the permissions of the person who issued the key. Nothing is sent to a customer this way.', [
            'method' => ['type' => 'string', 'enum' => ['POST', 'PATCH', 'PUT']],
            'path' => ['type' => 'string', 'description' => 'A path from app_actions with ids filled in.'],
            'body' => ['type' => 'object', 'description' => 'The fields to save. A wrong one is answered with what is expected.'],
        ]],
        'propose_message' => ['app:write', 'Ask for a saved message to be sent to a lead. It waits in Mohtam until a person approves it.', [
            'lead_id' => ['type' => 'string'],
            'channel' => ['type' => 'string', 'enum' => ['whatsapp', 'email']],
            'template_id' => ['type' => 'string', 'description' => 'From app_read message-templates.'],
        ]],
        'propose_ad_change' => ['app:write', 'Ask for a change to a campaign (pause, resume, budget). It waits in Mohtam until a person approves it; nothing changes on the ad platform before that.', [
            'campaign_id' => ['type' => 'string', 'description' => 'From app_read campaigns.'],
            'action' => ['type' => 'string', 'enum' => ['pause', 'resume', 'update_budget']],
            'daily_budget_minor' => ['type' => 'integer', 'description' => 'For update_budget: the new daily budget in minor units.'],
            'reason' => ['type' => 'string'],
        ]],
    ];

    private const WRITES = ['add_lead_note', 'create_follow_up_task', 'app_change', 'propose_message', 'propose_ad_change'];

    public function __construct(private PublicApiController $leads, private AppAccess $access) {}

    public function __invoke(Request $request): JsonResponse
    {
        $body = $request->json()->all();

        if (! is_array($body) || ($body['jsonrpc'] ?? null) !== '2.0' || ! is_string($body['method'] ?? null)) {
            return $this->error(null, -32600, 'Invalid request.');
        }

        $id = $body['id'] ?? null;
        $key = $request->attributes->get('api_key');
        $params = is_array($body['params'] ?? null) ? $body['params'] : [];

        // A notification has no id and gets no answer.
        if (! array_key_exists('id', $body)) {
            return response()->json(null, 202);
        }

        return match ($body['method']) {
            'initialize' => $this->result($id, [
                'protocolVersion' => self::PROTOCOL,
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => 'mohtam', 'version' => '1'],
            ]),
            'ping' => $this->result($id, (object) []),
            'tools/list' => $this->result($id, ['tools' => $this->definitions($key)]),
            'tools/call' => $this->call($request, $id, $key, $params),
            default => $this->error($id, -32601, 'Method not found.'),
        };
    }

    /** @return list<array<string,mixed>> */
    private function definitions(ApiKey $key): array
    {
        $tools = [];

        foreach (self::TOOLS as $name => [$scope, $description, $properties]) {
            if (! $key->allows($scope)) {
                continue;
            }

            $tools[] = [
                'name' => $name,
                'description' => $description,
                'inputSchema' => ['type' => 'object', 'properties' => (object) $properties],
                'annotations' => ['readOnlyHint' => ! in_array($name, self::WRITES, true), 'destructiveHint' => false],
            ];
        }

        return $tools;
    }

    private function call(Request $request, $id, ApiKey $key, array $params): JsonResponse
    {
        $name = $params['name'] ?? null;
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if (! is_string($name) || ! isset(self::TOOLS[$name])) {
            return $this->error($id, -32602, 'Unknown tool.');
        }

        // Same answer as an unknown tool: a key is not told about tools it may not use.
        if (! $key->allows(self::TOOLS[$name][0])) {
            return $this->error($id, -32602, 'Unknown tool.');
        }

        $data = match ($name) {
            'list_leads' => $this->listLeads($arguments, $key),
            'get_lead' => $this->getLead($arguments, $key),
            'count_leads_by_status' => $this->countByStatus(),
            'list_projects' => Project::query()->orderBy('name')->limit(100)->get()
                ->map(fn (Project $p) => ['id' => $p->uuid, 'name' => $p->name])->all(),
            'leads_report' => $this->report($arguments),
            'add_lead_note' => $this->addNote($key, $arguments),
            'create_follow_up_task' => $this->createTask($key, $arguments),
            'app_actions' => ['read' => AppAccess::READS, 'change' => AppAccess::CHANGES],
            'app_read' => $this->app($request, $key, 'GET', $arguments, 'query'),
            'app_change' => in_array($arguments['method'] ?? null, ['POST', 'PATCH', 'PUT'], true) ? $this->app($request, $key, $arguments['method'], $arguments, 'body') : null,
            'propose_message' => $this->proposeMessage($key, $arguments),
            'propose_ad_change' => $this->proposeAdChange($key, $arguments),
        };

        if ($data === null) {
            return $this->result($id, ['content' => [['type' => 'text', 'text' => 'Not found.']], 'isError' => true]);
        }

        return $this->result($id, ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]]);
    }

    private function listLeads(array $arguments, ApiKey $key): array
    {
        $query = Lead::query()->with(['project:id,uuid,name', 'assignee:id,uuid,name'])->orderByDesc('id');

        if (is_string($status = $arguments['status'] ?? null) && LeadStatus::tryFrom($status)) {
            $query->where('status', $status);
        }

        $limit = max(1, min((int) ($arguments['limit'] ?? 20), 50));

        return $query->limit($limit)->get()->map(fn (Lead $lead) => $this->withinIssuersRole($this->leads->lead($lead), $key))->all();
    }

    private function getLead(array $arguments, ApiKey $key): ?array
    {
        $uuid = $arguments['id'] ?? null;

        if (! is_string($uuid) || ! preg_match('/^[0-9a-f-]{36}$/i', $uuid)) {
            return null;
        }

        $lead = Lead::query()->with(['project:id,uuid,name', 'assignee:id,uuid,name'])->where('uuid', $uuid)->first();

        return $lead ? $this->withinIssuersRole($this->leads->lead($lead), $key) : null;
    }

    /**
     * What the person who issued the key may see, not what the key's scope alone would give: without `contacts.view` no
     * phone number or email address leaves, at any depth and in any text. An issuer who is gone gets none either.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function withinIssuersRole(array $row, ApiKey $key): array
    {
        $user = $this->issuer($key);

        if ($user !== null && Permissions::has($user, 'contacts.view')) {
            return $row;
        }

        $strip = function ($value) use (&$strip) {
            if (is_string($value)) {
                return HideRestrictedFields::redact($value);
            }

            if (! is_array($value)) {
                return $value;
            }

            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && in_array($k, HideRestrictedFields::contactKeys(), true)) {
                    continue;
                }
                $out[$k] = $strip($v);
            }

            return $out;
        };

        return $strip($row);
    }

    private function countByStatus(): array
    {
        return Lead::query()->selectRaw('status, count(*) as total')->groupBy('status')->get()
            ->mapWithKeys(fn ($row) => [is_object($row->status) ? $row->status->value : (string) $row->status => (int) $row->total])
            ->all();
    }

    private function report(array $arguments): array
    {
        $days = max(1, min((int) ($arguments['days'] ?? 30), 365));
        $leads = fn () => Lead::query()->where('created_at', '>=', now()->subDays($days));
        $counts = fn (string $column) => $leads()->toBase()->selectRaw("coalesce({$column}, 'unknown') as name, count(*) as total")->groupBy('name')->pluck('total', 'name')->map(fn ($n) => (int) $n)->all();

        return ['days' => $days, 'total' => $leads()->count(), 'by_status' => $counts('status'), 'by_source' => $counts('source')];
    }

    private function addNote(ApiKey $key, array $arguments): ?array
    {
        $lead = $this->findLead($arguments);
        $body = trim(is_string($arguments['body'] ?? null) ? $arguments['body'] : '');

        if (! $lead || $body === '' || mb_strlen($body) > 2000 || ! $key->creator) {
            return null;
        }

        LeadNote::create(['lead_id' => $lead->id, 'user_id' => $key->creator->id, 'body' => $body]);
        app(ActivityLogger::class)->log($lead, ActivityType::NoteAdded, $key->creator, Str::limit($body, 120));
        app(AuditLogger::class)->log('mcp.note_added', $key->creator, $lead, ['api_key' => $key->name]);

        return ['added' => true, 'lead_id' => $lead->uuid];
    }

    private function createTask(ApiKey $key, array $arguments): ?array
    {
        $lead = $this->findLead($arguments);
        $title = trim(is_string($arguments['title'] ?? null) ? $arguments['title'] : '');

        if (! $lead || $title === '' || mb_strlen($title) > 190 || ! $key->creator) {
            return null;
        }

        // The same open task asked for twice (a client that retries) is one task.
        $task = Task::query()->where('lead_id', $lead->id)->where('title', $title)->where('status', 'open')->first()
            ?? Task::create([
                'lead_id' => $lead->id, 'project_id' => $lead->project_id, 'title' => $title, 'status' => 'open',
                'assigned_to' => $lead->assigned_to ?? $key->creator->id, 'created_by' => $key->creator->id,
                'due_at' => now()->addHours(max(1, min((int) ($arguments['due_in_hours'] ?? 24), 720))),
            ]);

        if ($task->wasRecentlyCreated) {
            app(AuditLogger::class)->log('mcp.task_created', $key->creator, $lead, ['api_key' => $key->name]);
        }

        return ['task_id' => $task->uuid, 'due_at' => $task->due_at?->toIso8601String()];
    }

    /** A screen of the app, as the person who issued the key; nothing once that person is switched off. */
    private function app(Request $request, ApiKey $key, string $method, array $arguments, string $payload): ?array
    {
        $user = $this->issuer($key);

        if (! $user || ! is_string($arguments['path'] ?? null)) {
            return null;
        }

        $result = $this->access->call($user, $method, $arguments['path'], is_array($arguments[$payload] ?? null) ? $arguments[$payload] : [], $request);

        if ($result !== null && $method !== 'GET') {
            app(AuditLogger::class)->log('mcp.changed', $user, null, ['api_key' => $key->name, 'call' => $method.' '.mb_substr($arguments['path'], 0, 200), 'status' => $result['status']]);
        }

        return $result;
    }

    /** A message to a customer is a person's decision: it is filed beside the automation's own recommendations. */
    private function proposeMessage(ApiKey $key, array $arguments): ?array
    {
        $user = $this->issuer($key);
        $channel = $arguments['channel'] ?? null;
        $lead = $this->findLead(['id' => $arguments['lead_id'] ?? null]);
        $template = is_string($arguments['template_id'] ?? null) && Str::isUuid($arguments['template_id'])
            ? MessageTemplate::query()->where('uuid', $arguments['template_id'])->where('channel', $channel)->active()->first()
            : null;

        if (! $user || ! $lead || ! $template || ! $user->can('update', $lead) || ! $this->personMay($user, 'POST', "leads/{$lead->uuid}/messages")) {
            return null;
        }

        $action = ['type' => "send_{$channel}", 'template_uuid' => $template->uuid, 'rule_name' => 'اقتراح من المساعد'];
        $entry = app(ActionLog::class)->record($lead, null, 'mcp.proposal', $action, AutomationActionLog::NEEDS_HUMAN, [
            'description' => "اقتراح من المساعد — ينتظر موافقتك: إرسال «{$template->name}»",
        ], AutomationRule::MODE_RECOMMEND);
        ImportantAlerts::messageNeedsApproval($lead, (string) $channel, (string) $key->name);
        app(AuditLogger::class)->log('mcp.message_proposed', $user, $lead, ['api_key' => $key->name, 'template' => $template->name]);

        return ['waiting_for_approval' => true, 'id' => $entry?->uuid];
    }

    /** Always filed as an assistant's proposal: it is never approved by itself, whatever the workspace lets a person do in one click. */
    private function proposeAdChange(ApiKey $key, array $arguments): ?array
    {
        $user = $this->issuer($key);
        $campaign = is_string($arguments['campaign_id'] ?? null) && Str::isUuid($arguments['campaign_id'])
            ? Campaign::query()->where('uuid', $arguments['campaign_id'])->first() : null;
        $action = $arguments['action'] ?? null;
        $reason = trim((string) ($arguments['reason'] ?? ''));
        $budget = $arguments['daily_budget_minor'] ?? null;

        if (! $user || ! $campaign || $reason === '' || ! in_array($action, ['pause', 'resume', 'update_budget'], true)
            || ($action === 'update_budget' && (! is_int($budget) || $budget < 1))
            || ! $user->can('export', Lead::class) || ! $this->personMay($user, 'POST', 'action-proposals')) {
            return null;
        }

        $proposal = app(ActionGateway::class)->propose([
            'action' => $action, 'platform' => $campaign->platform, 'campaign_id' => $campaign->id, 'project_id' => $campaign->project_id,
            'payload' => $action === 'update_budget' ? ['daily_budget_minor' => $budget] : [], 'reason' => Str::limit($reason, 2000, ''),
        ], $user, 'assistant');

        return ['waiting_for_approval' => $proposal->status === ActionProposal::PENDING, 'status' => $proposal->status, 'id' => $proposal->uuid];
    }

    /**
     * The permission table's answer for the person behind the key, to the very request that person would make on screen
     * to do the same thing: a proposal is never a way around a role the person does not have.
     */
    private function personMay(User $user, string $method, string $path): bool
    {
        $request = Request::create('/api/v1/'.$path, $method);
        $request->setUserResolver(static fn () => $user);

        return ! app(EnforcePermissions::class)->refuses($request);
    }

    private function issuer(ApiKey $key): ?User
    {
        $user = $key->creator;

        return $user && $user->is_active && $user->tenant_id === $key->tenant_id ? $user : null;
    }

    private function findLead(array $arguments): ?Lead
    {
        $uuid = $arguments['id'] ?? null;

        return is_string($uuid) && preg_match('/^[0-9a-f-]{36}$/i', $uuid) ? Lead::query()->where('uuid', $uuid)->first() : null;
    }

    private function result($id, mixed $result): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error($id, int $code, string $message): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }
}
