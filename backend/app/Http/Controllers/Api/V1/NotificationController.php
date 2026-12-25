<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Notifications\AlertKinds;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * In-app notifications. The bell reads the latest few; the notification centre pages through all of them with
 * filters. Every query starts from the signed-in person's own notifications AND their workspace, so one person
 * (or one workspace) can never read, count or change another's.
 */
class NotificationController extends Controller
{
    private const SEVERITIES = ['critical', 'warning', 'info'];

    public function index(Request $request)
    {
        $data = $request->validate([
            'read' => ['sometimes', Rule::in(['all', 'unread', 'read'])],
            'severity' => ['sometimes', Rule::in(self::SEVERITIES)],
            'category' => ['sometimes', Rule::in(AlertKinds::CATEGORIES)],
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'project' => ['sometimes', 'nullable', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $perPage = (int) ($data['per_page'] ?? 30);
        $page = (int) ($data['page'] ?? 1);

        $query = $this->filtered($this->own($request), $data)->latest();
        $total = (clone $query)->toBase()->getCountForPagination();
        $rows = $query->forPage($page, $perPage)->get();

        return ApiResponse::success([
            'notifications' => $rows->map(fn ($n) => $this->present($n))->values(),
            'unread_count' => $this->own($request)->whereNull('read_at')->count(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'has_more' => $page * $perPage < $total],
            'counts' => $this->counts($request),
        ]);
    }

    public function markRead(Request $request, string $id)
    {
        $this->own($request)->where('id', $id)->firstOrFail()->markAsRead();

        return ApiResponse::success(null);
    }

    public function markUnread(Request $request, string $id)
    {
        $this->own($request)->where('id', $id)->firstOrFail()->markAsUnread();

        return ApiResponse::success(null);
    }

    /** Everything unread, or — with the same filters the screen shows — only what the person is looking at. */
    public function markAllRead(Request $request)
    {
        $data = $request->validate([
            'severity' => ['sometimes', Rule::in(self::SEVERITIES)],
            'category' => ['sometimes', Rule::in(AlertKinds::CATEGORIES)],
        ]);

        // One UPDATE, not one per notification.
        $this->filtered($this->own($request)->whereNull('read_at'), $data)->update(['read_at' => now()]);

        return ApiResponse::success(null);
    }

    /** @return Builder<DatabaseNotification> */
    private function own(Request $request): Builder
    {
        $user = $request->user();

        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->where('tenant_id', $user->tenant_id);
    }

    /**
     * @param  Builder<DatabaseNotification>  $query
     * @param  array<string,mixed>  $filters
     * @return Builder<DatabaseNotification>
     */
    private function filtered(Builder $query, array $filters): Builder
    {
        $read = $filters['read'] ?? 'all';

        if ($read === 'unread') {
            $query->whereNull('read_at');
        } elseif ($read === 'read') {
            $query->whereNotNull('read_at');
        }

        if (isset($filters['severity'])) {
            $filters['severity'] === 'info'
                ? $query->whereRaw("coalesce(data->>'severity', '') not in ('critical', 'warning')")
                : $query->whereRaw("data->>'severity' = ?", [$filters['severity']]);
        }

        if (isset($filters['category'])) {
            $query->whereIn('data->kind', AlertKinds::kindsOf($filters['category']));
        }

        // A notification names its lead, not its project: the project is read from that lead under this workspace's scope,
        // so another workspace's project id (or any alert that names no lead) matches nothing.
        if (filled($filters['project'] ?? null)) {
            $leads = Lead::query()->whereHas('project', fn ($p) => $p->where('uuid', $filters['project']))->selectRaw('leads.uuid::text');
            $query->whereIn(DB::raw("data->>'lead_id'"), $leads);
        }

        if (filled($filters['q'] ?? null)) {
            $like = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
            $query->where(fn (Builder $q) => $q->whereRaw("data->>'title' ilike ?", [$like])->orWhereRaw("data->>'body' ilike ?", [$like]));
        }

        return $query;
    }

    /** What is waiting, by how serious and by kind — so a filter chip can say how many it would show. @return array<string,mixed> */
    private function counts(Request $request): array
    {
        $unread = $this->own($request)->whereNull('read_at')->get(['data']);
        $severity = fn (DatabaseNotification $n) => in_array($n->data['severity'] ?? null, ['critical', 'warning'], true) ? $n->data['severity'] : 'info';

        return [
            'severity' => $unread->groupBy($severity)->map->count()->all(),
            'category' => $unread->groupBy(fn (DatabaseNotification $n) => AlertKinds::categoryOf($n->data['kind'] ?? null) ?? 'other')->map->count()->all(),
        ];
    }

    /** @return array<string,mixed> */
    private function present(DatabaseNotification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'data' => $n->data,
            'category' => AlertKinds::categoryOf($n->data['kind'] ?? null),
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at->toIso8601String(),
        ];
    }
}
