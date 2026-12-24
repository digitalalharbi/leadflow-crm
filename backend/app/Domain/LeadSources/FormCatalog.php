<?php

namespace App\Domain\LeadSources;

use App\Domain\Campaigns\AdPlatform;
use App\Domain\Campaigns\AdPlatformRegistry;
use App\Models\AdAccount;
use App\Models\AdConnection;
use App\Models\Lead;
use App\Models\LeadFormMapping;
use App\Models\Project;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The forms a workspace can tie to a project, from two honest sources:
 *
 *   approved  what the platform itself lists through the workspace's approved ad connection (only where the platform has a call for it)
 *   seen      forms whose leads already arrived, even when nobody tied them to anything
 *
 * A form that has leads but no mapping is the "unmapped" state: it never disappears until somebody ties it to a project.
 * Nothing here writes, and no answer, name or phone is read: only form ids, counts and dates.
 */
class FormCatalog
{
    public const HERE = 'mapped_here';

    public const ELSEWHERE = 'mapped_elsewhere';

    public const UNMAPPED = 'unmapped';

    public function __construct(private AdPlatformRegistry $registry) {}

    /**
     * @return array{supported: bool, error: ?string, forms: list<array<string,mixed>>}
     */
    public function for(Project $project, string $provider): array
    {
        $approved = $this->approved($provider);
        $seen = $this->seen($provider);
        $maps = LeadFormMapping::query()->where('provider', $provider)->get()->keyBy('form_ref');
        $forms = [];

        foreach ($approved['forms'] as $form) {
            $forms[$form['external_id']] = ['form_ref' => $form['external_id'], 'form_name' => $form['name'], 'account' => $form['account'] ?? null, 'origin' => 'approved', 'platform_status' => $form['status'] ?? null];
        }

        foreach ($seen as $ref => $row) {
            $forms[$ref] ??= ['form_ref' => $ref, 'form_name' => $row->form_name, 'account' => null, 'origin' => 'seen', 'platform_status' => null];
            $forms[$ref]['origin'] = isset($forms[$ref]['account']) || $forms[$ref]['platform_status'] !== null || in_array($ref, array_column($approved['forms'], 'external_id'), true) ? 'both' : 'seen';
            $forms[$ref]['form_name'] ??= $row->form_name;
        }

        $out = [];

        foreach ($forms as $ref => $form) {
            $map = $maps->get((string) $ref);
            $row = $seen[(string) $ref] ?? null;
            $state = match (true) {
                $map === null => self::UNMAPPED,
                $map->project_id === $project->id => self::HERE,
                default => self::ELSEWHERE,
            };

            $out[] = $form + [
                'state' => $state,
                // Another project's name is not shown: a project manager sees only that the form is taken.
                'mapping_id' => $state === self::HERE ? $map->uuid : null,
                'leads' => (int) ($row->leads ?? 0),
                'leads_without_project' => (int) ($row->without_project ?? 0),
                'last_seen_at' => $row?->last_at ? Carbon::parse($row->last_at)->toIso8601String() : null,
            ];
        }

        usort($out, fn (array $a, array $b) => [$a['state'] === self::UNMAPPED ? 0 : 1, -$a['leads']] <=> [$b['state'] === self::UNMAPPED ? 0 : 1, -$b['leads']]);

        return ['supported' => $approved['supported'], 'error' => $approved['error'], 'forms' => $out];
    }

    /**
     * Forms that have leads and no active mapping at all, across the workspace: the processing queue.
     *
     * @return list<array{provider: string, form_ref: string, form_name: ?string, leads: int, leads_without_project: int, last_seen_at: ?string}>
     */
    public function unmapped(): array
    {
        $mapped = LeadFormMapping::query()->where('is_active', true)->get(['provider', 'form_ref'])->map(fn ($m) => $m->provider.'|'.$m->form_ref)->flip();
        $rows = Lead::query()->reorder()->whereIn('provider', LeadFormMapping::PROVIDERS)->whereNotNull('form_id')->where('form_id', '!=', '')
            ->selectRaw('provider, form_id, max(form_name) as form_name, count(*) as leads, sum(case when project_id is null then 1 else 0 end) as without_project, max(leads.created_at) as last_at')
            ->groupBy('provider', 'form_id')->orderByDesc('last_at')->limit(200)->toBase()->get();

        return $rows->reject(fn ($r) => $mapped->has($r->provider.'|'.$r->form_id))->map(fn ($r) => [
            'provider' => (string) $r->provider, 'form_ref' => (string) $r->form_id, 'form_name' => $r->form_name,
            'leads' => (int) $r->leads, 'leads_without_project' => (int) $r->without_project,
            'last_seen_at' => $r->last_at ? Carbon::parse($r->last_at)->toIso8601String() : null,
        ])->values()->all();
    }

    /** @return array<string,object> form id => {form_name, leads, without_project, last_at} */
    private function seen(string $provider): array
    {
        return Lead::query()->reorder()->where('provider', $provider)->whereNotNull('form_id')->where('form_id', '!=', '')
            ->selectRaw('form_id, max(form_name) as form_name, count(*) as leads, sum(case when project_id is null then 1 else 0 end) as without_project, max(leads.created_at) as last_at')
            ->groupBy('form_id')->toBase()->get()->keyBy(fn ($r) => (string) $r->form_id)->all();
    }

    /** @return array{supported: bool, error: ?string, forms: list<array{external_id: string, name: ?string, status: ?string, account?: ?string}>} */
    private function approved(string $provider): array
    {
        $none = ['supported' => false, 'error' => null, 'forms' => []];

        if (! in_array($provider, AdPlatform::values(), true)) {
            return $none;
        }

        $adapter = $this->registry->get($provider);
        $connection = AdConnection::for($provider);

        // No approval, or a platform with no call that lists forms (Snapchat lists none through its list call, X by export only).
        if (! $connection?->exists || ! $adapter->isConfigured($connection)) {
            return ['supported' => $adapter->isImplemented(), 'error' => 'not_connected', 'forms' => []];
        }

        $forms = [];

        try {
            foreach (AdAccount::query()->where('platform', $provider)->get() as $account) {
                $list = $adapter->leadForms($connection, $account);

                if ($list === null) {
                    return $none;
                }

                foreach ($list as $form) {
                    $forms[] = $form + ['account' => $account->name ?? $account->external_id];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return ['supported' => true, 'error' => 'platform_refused', 'forms' => $forms];
        }

        return ['supported' => true, 'error' => null, 'forms' => $forms];
    }
}
