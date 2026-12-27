<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SalesTeam;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sales teams: named groups of people inside one workspace, so a goal can belong to a group.
 * A manager sets them and reads all; a rep reads only the teams they are in; a partner window sees none.
 * Members must be active people of this workspace. A team is never deleted here: goals and history stay.
 */
class SalesTeamController extends Controller
{
    public function __construct(private AuditLogger $audit, private TenantContext $tenants) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_if($user->isExternal(), 403);

        $teams = SalesTeam::query()->with('members:id,uuid,name')->orderBy('name')
            ->when(! $user->seesAllLeads(), fn ($q) => $q->whereHas('members', fn ($m) => $m->where('users.id', $user->id)))
            ->get();

        return ApiResponse::success(['teams' => $teams->map(fn (SalesTeam $t) => $this->present($t))->values()->all()]);
    }

    public function store(Request $request)
    {
        $user = $this->manager($request);
        $data = $this->validated($request);

        $team = DB::transaction(function () use ($data, $user) {
            $team = SalesTeam::create(['name' => $data['name'], 'created_by' => $user->id]);
            $this->sync($team, $data['members'] ?? []);

            return $team;
        });

        $this->audit->log('sales_team.created', $user, $team, ['name' => $team->name, 'members' => count($data['members'] ?? []), 'after' => ['name' => $team->name, 'members' => $team->members()->pluck('users.uuid')->sort()->values()->all()]]);

        return ApiResponse::success($this->present($team->load('members:id,uuid,name')), null, 201);
    }

    public function update(Request $request, string $uuid)
    {
        $user = $this->manager($request);
        $team = SalesTeam::query()->where('uuid', $uuid)->firstOrFail();
        $data = $this->validated($request);

        $before = ['name' => $team->name, 'members' => $team->members()->pluck('users.uuid')->sort()->values()->all()];

        DB::transaction(function () use ($team, $data) {
            $team->update(['name' => $data['name']]);
            $this->sync($team, $data['members'] ?? []);
        });

        $this->audit->log('sales_team.updated', $user, $team, ['name' => $team->name, 'members' => count($data['members'] ?? []), 'before' => $before, 'after' => ['name' => $team->name, 'members' => $team->members()->pluck('users.uuid')->sort()->values()->all()]]);

        return ApiResponse::success($this->present($team->load('members:id,uuid,name')));
    }

    private function manager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->seesAllLeads() && ! $user->isExternal(), 403);

        return $user;
    }

    /** @return array{name:string,members?:list<string>} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'members' => ['sometimes', 'array', 'max:200'],
            'members.*' => ['uuid'],
        ]);
    }

    /** Only active people of this workspace can be members; anyone else is refused, not skipped. */
    private function sync(SalesTeam $team, array $uuids): void
    {
        $uuids = array_values(array_unique($uuids));
        $people = User::query()->inWorkspace()->where('is_active', true)->whereIn('uuid', $uuids)->pluck('id');
        abort_if($people->count() !== count($uuids), 422, 'Someone is not in this workspace.');

        $tenantId = $this->tenants->id();
        $team->members()->sync($people->mapWithKeys(fn ($id) => [$id => ['tenant_id' => $tenantId]])->all());
    }

    /** @return array<string,mixed> */
    private function present(SalesTeam $team): array
    {
        return [
            'id' => $team->uuid,
            'name' => $team->name,
            'members' => $team->members->map(fn (User $u) => ['id' => $u->uuid, 'name' => $u->name])->values()->all(),
        ];
    }
}
