<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A Model Context Protocol server (JSON-RPC 2.0) so an AI client can read a company's data.
 *
 * It adds no way in: the door is the company's own API key (AuthenticateApiKey), which fixes the tenant and carries its
 * scopes. Each tool names the scope it needs, `tools/list` offers only the tools the key may call, and `tools/call`
 * checks again. Every tool is read-only; every query runs under the key's tenant context, so another company's id is
 * "not found". Nothing here writes.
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
    ];

    public function __construct(private PublicApiController $leads) {}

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
            'tools/call' => $this->call($id, $key, $params),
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
                'annotations' => ['readOnlyHint' => true],
            ];
        }

        return $tools;
    }

    private function call($id, ApiKey $key, array $params): JsonResponse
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
            'list_leads' => $this->listLeads($arguments),
            'get_lead' => $this->getLead($arguments),
            'count_leads_by_status' => $this->countByStatus(),
            'list_projects' => Project::query()->orderBy('name')->limit(100)->get()
                ->map(fn (Project $p) => ['id' => $p->uuid, 'name' => $p->name])->all(),
        };

        if ($data === null) {
            return $this->result($id, ['content' => [['type' => 'text', 'text' => 'Not found.']], 'isError' => true]);
        }

        return $this->result($id, ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]]);
    }

    private function listLeads(array $arguments): array
    {
        $query = Lead::query()->with(['project:id,uuid,name', 'assignee:id,uuid,name'])->orderByDesc('id');

        if (is_string($status = $arguments['status'] ?? null) && LeadStatus::tryFrom($status)) {
            $query->where('status', $status);
        }

        $limit = max(1, min((int) ($arguments['limit'] ?? 20), 50));

        return $query->limit($limit)->get()->map(fn (Lead $lead) => $this->leads->lead($lead))->all();
    }

    private function getLead(array $arguments): ?array
    {
        $uuid = $arguments['id'] ?? null;

        if (! is_string($uuid) || ! preg_match('/^[0-9a-f-]{36}$/i', $uuid)) {
            return null;
        }

        $lead = Lead::query()->with(['project:id,uuid,name', 'assignee:id,uuid,name'])->where('uuid', $uuid)->first();

        return $lead ? $this->leads->lead($lead) : null;
    }

    private function countByStatus(): array
    {
        return Lead::query()->selectRaw('status, count(*) as total')->groupBy('status')->get()
            ->mapWithKeys(fn ($row) => [is_object($row->status) ? $row->status->value : (string) $row->status => (int) $row->total])
            ->all();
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
