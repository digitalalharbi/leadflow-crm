<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Entitlements;
use App\Domain\Mcp\AssistantApproval;
use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The endpoints an assistant uses to connect, and the two the approval screen uses. */
class AssistantApprovalController extends Controller
{
    public function __construct(private AssistantApproval $approval) {}

    /** RFC 9728: who guards the MCP endpoint. */
    public function resource(): JsonResponse
    {
        $base = AssistantApproval::base();

        return response()->json([
            'resource' => $base.'/api/v1/public/mcp', 'authorization_servers' => [$base],
            'scopes_supported' => AssistantApproval::SCOPES, 'bearer_methods_supported' => ['header'],
        ]);
    }

    /** RFC 8414: where to register, ask and exchange. */
    public function server(): JsonResponse
    {
        $base = AssistantApproval::base();

        return response()->json([
            'issuer' => $base,
            'authorization_endpoint' => $base.'/connect/authorize',
            'token_endpoint' => $base.'/api/v1/oauth/token',
            'registration_endpoint' => $base.'/api/v1/oauth/clients',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => AssistantApproval::SCOPES,
        ]);
    }

    /** RFC 7591: an assistant introduces itself. It gains nothing until a person approves. */
    public function register(Request $request): JsonResponse
    {
        $uris = $request->input('redirect_uris');

        if (! is_array($uris) || $uris === [] || count($uris) > 5
            || collect($uris)->contains(fn ($u) => ! is_string($u) || strlen($u) > 500 || ! AssistantApproval::acceptableRedirect($u))) {
            return response()->json(['error' => 'invalid_redirect_uri'], 400);
        }

        $name = trim(strip_tags((string) $request->input('client_name')));
        $client = $this->approval->register(mb_substr($name !== '' ? $name : 'AI assistant', 0, 80), $uris);

        return response()->json([
            'client_id' => $client->client_id, 'client_name' => $client->name, 'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    public function token(Request $request): JsonResponse
    {
        $field = fn (string $key): string => is_string($request->input($key)) ? $request->input($key) : '';

        $tokens = match ($field('grant_type')) {
            'authorization_code' => $this->approval->exchange($field('code'), $field('code_verifier'), $field('client_id'), $field('redirect_uri')),
            'refresh_token' => $this->approval->refresh($field('refresh_token'), $field('client_id')),
            default => null,
        };

        return response()->json($tokens ?? ['error' => 'invalid_grant'], $tokens ? 200 : 400)->header('Cache-Control', 'no-store');
    }

    /** What the approval screen shows before anybody presses anything. */
    public function show(Request $request)
    {
        $this->guard($request);
        $data = $request->validate(['client_id' => ['required', 'string', 'max:48'], 'redirect_uri' => ['required', 'string', 'max:500']]);
        $client = $this->approval->client($data['client_id'], $data['redirect_uri']);

        if (! $client) {
            return ApiResponse::error('This connection request is not valid.', null, 422);
        }

        return ApiResponse::success(['name' => $client->name, 'host' => parse_url($data['redirect_uri'], PHP_URL_HOST)]);
    }

    public function approve(Request $request, AuditLogger $audit)
    {
        $this->guard($request);
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:48'],
            'redirect_uri' => ['required', 'string', 'max:500'],
            'code_challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43,128}$/'],
            'state' => ['nullable', 'string', 'max:500'],
            'write' => ['required', 'boolean'],
        ]);
        $client = $this->approval->client($data['client_id'], $data['redirect_uri']);

        if (! $client) {
            return ApiResponse::error('This connection request is not valid.', null, 422);
        }

        $scopes = $data['write'] ? AssistantApproval::SCOPES : ['app:read'];
        $code = $this->approval->code($request->user(), $client, $data['redirect_uri'], $data['code_challenge'], $scopes);
        $audit->log('assistant.approved', $request->user(), null, ['name' => $client->name, 'scopes' => $scopes]);

        $query = http_build_query(array_filter(['code' => $code, 'state' => $data['state'] ?? null], fn ($v) => $v !== null));

        return ApiResponse::success(['redirect' => $data['redirect_uri'].(str_contains($data['redirect_uri'], '?') ? '&' : '?').$query]);
    }

    /** The same people who may issue a key by hand: the connection is one. */
    private function guard(Request $request): void
    {
        $user = $request->user();

        abort_unless($user->usesMatrix() || $user->isAdmin(), 403, 'Your role does not include this.');
        abort_if($user->isProjectScoped(), 403, 'Your role does not include this.');
        abort_unless(Entitlements::for(app(TenantContext::class)->get())->has('api'), 402, 'The API is not included in this workspace’s plan.');
    }
}
