import { useEffect, useMemo, useState } from 'react'
import { Hint } from '@/components/boards/Hint'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Badge, BoardCard, BoardGrid, Button, Card, CardBody, ErrorState, Input, PageHeader, Sheet, Skeleton, Tabs } from '@/components/ui'
import { CapabilityMatrix } from '@/components/access/CapabilityMatrix'
import { RoleCard, areasHeld } from '@/components/access/RoleCard'
import { PersonPreview } from '@/components/access/PersonPreview'
import { SeenBoard } from '@/components/access/SeenBoard'
import { useApiError } from '@/hooks/useApiError'
import {
  createRole, deleteRole, fetchAccess, fetchEffective, putRules, updateRole,
  type AccessRoleRow, type AccessRule, type AccessState, type ElementState,
} from '@/features/access'
import { fetchAssignableUsers, projectListQuery } from '@/features/leads'
import { useUi } from '@/stores/ui'
import type { UserRole } from '@/types/api'

type Tab = 'roles' | 'interface' | 'overrides' | 'preview'

const BASES: UserRole[] = ['sales_manager', 'marketing_manager', 'project_manager', 'finance', 'client_viewer', 'broker_viewer']

/**
 * The Role Builder and the Permission Matrix: who may do what, and who sees which piece of the
 * interface. Roles are built here, any role can be changed per permission and per element, and
 * three layers of rules (workspace → project → person) sit on top. The server enforces all of it;
 * this screen only edits it.
 */
export function AccessPage() {
  const { t } = useTranslation()
  const [tab, setTab] = useState<Tab>('roles')
  const [overrideUser, setOverrideUser] = useState('')
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['access'], queryFn: fetchAccess })

  return (
    <>
      <PageHeader title={t('access.title')} subtitle={t('access.subtitle')} />
      <Tabs
        className="mb-3"
        testId="access-tabs"
        value={tab}
        onChange={setTab}
        items={[
          { key: 'roles', label: t('access.tabRoles') },
          { key: 'interface', label: t('access.tabInterface') },
          { key: 'overrides', label: t('access.tabOverrides') },
          { key: 'preview', label: t('permBoard.tab') },
        ]}
      />
      {isLoading && <Skeleton className="h-72" />}
      {isError && <ErrorState onRetry={() => void refetch()} />}
      {data && tab === 'roles' && <RolesTab state={data} />}
      {data && tab === 'interface' && <InterfaceTab state={data} />}
      {data && tab === 'overrides' && <OverridesTab state={data} initialUser={overrideUser} />}
      {data && tab === 'preview' && <PersonPreview state={data} onOverride={(id) => { setOverrideUser(id); setTab('overrides') }} />}
    </>
  )
}

function useSave(done?: () => void, label?: () => string) {
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const { t } = useTranslation()
  const translateError = useApiError()

  return {
    onSuccess: () => {
      // The session's own access may have changed too.
      void queryClient.invalidateQueries({ queryKey: ['access'] })
      void queryClient.invalidateQueries({ queryKey: ['roles'] })
      // Says what was saved, so a person who changed three things knows which one went through.
      const what = label?.().trim()
      toast(what ? t('access.savedNamed', { name: what }) : t('settings.saved'), 'success')
      done?.()
    },
    onError: (caught: unknown) => toast(translateError(caught), 'error'),
  }
}

function roleName(role: AccessRoleRow, t: (key: string) => string) {
  return role.system ? t(`roles.${role.key}`) : role.name
}

/* ───────────────────────────── Roles ───────────────────────────── */

function RolesTab({ state }: { state: AccessState }) {
  const { t } = useTranslation()
  const [selected, setSelected] = useState<string>(state.roles.find((r) => !r.locked)?.key ?? state.roles[0].key)
  const [creating, setCreating] = useState(false)
  const role = state.roles.find((r) => r.key === selected) ?? state.roles[0]

  return (
    <div className="grid grid-cols-[minmax(0,1fr)] gap-3 lg:grid-cols-[16rem_minmax(0,1fr)]">
      <Card>
        <CardBody className="space-y-1" data-testid="access-role-list">
          {state.roles.map((r) => (
            <RoleCard
              key={r.key}
              testId={`access-role-${r.key}`}
              name={roleName(r, t)}
              custom={!r.system}
              locked={r.locked}
              held={areasHeld(r.grants, state.resources, r.locked)}
              total={state.resources.length}
              people={r.users_count}
              selected={!creating && r.key === selected}
              onSelect={() => { setSelected(r.key); setCreating(false) }}
            />
          ))}
          <Button variant="outline" size="sm" className="mt-2 w-full" icon={<Plus className="size-4" />} onClick={() => setCreating(true)} data-testid="access-new-role">
            {t('access.newRole')}
          </Button>
        </CardBody>
      </Card>

      {creating
        ? <RoleEditor key="new" state={state} role={null} onDone={(key) => { setCreating(false); if (key) setSelected(key) }} />
        : <RoleEditor key={role.key} state={state} role={role} onDone={(key) => key && setSelected(key)} />}
    </div>
  )
}

function RoleEditor({ state, role, onDone }: { state: AccessState; role: AccessRoleRow | null; onDone: (key?: string) => void }) {
  const { t } = useTranslation()
  const [name, setName] = useState(role?.name ?? '')
  const [description, setDescription] = useState(role?.description ?? '')
  const [base, setBase] = useState<UserRole>(role?.base_role ?? 'sales_manager')
  const [scoped, setScoped] = useState(role?.scoped ?? false)
  const [external, setExternal] = useState(role?.external ?? false)
  const [grants, setGrants] = useState<Record<string, string[]>>(role?.grants ?? {})

  const locked = role?.locked ?? false
  const custom = role === null || !role.system

  // What this role would see right now, drawn from the chips as they stand: a preview, not a save.
  const heldSet = useMemo(() => new Set(locked
    ? state.resources.flatMap((r) => state.actions.map((a) => `${r}.${a}`))
    : Object.entries(grants).flatMap(([r, acts]) => acts.map((a) => `${r}.${a}`))), [grants, locked, state])

  const save = useMutation({
    mutationFn: async () => {
      if (role === null) {
        return (await createRole({ name, description: description || null, base_role: base, project_scoped: scoped, external, grants })).role.key
      }
      await updateRole(role.key, custom ? { name, description: description || null, project_scoped: scoped, external, grants } : { grants })

      return role.key
    },
    ...useSave(undefined, () => name || (role ? roleName(role, t) : '')),
  })
  const remove = useMutation({ mutationFn: () => deleteRole(role?.id as string), ...useSave(() => onDone()) })

  return (
    <Card>
      <CardBody className="space-y-3" data-testid="access-role-editor">
        <div className="flex flex-wrap items-center gap-2">
          <h2 className="t-h3">{role === null ? t('access.newRole') : custom ? role.name : t(`roles.${role.key}`)}</h2>
          {role && !role.enforced && <Badge tone="warning">{t('access.legacyNote')}</Badge>}
          {locked && <Badge tone="neutral">{t('access.adminLocked')}</Badge>}
        </div>

        {custom && (
          <div className="grid gap-3 sm:grid-cols-2">
            <Input label={t('access.roleName')} value={name} onChange={(e) => setName(e.target.value)} data-testid="access-role-name" />
            <Input label={t('access.roleDescription')} value={description} onChange={(e) => setDescription(e.target.value)} />
            {role === null && (
              <OptionChips
                label={t('access.behavesLike')}
                testId="access-role-base"
                value={base}
                onChange={(v) => setBase(v as UserRole)}
                options={BASES.map((b) => ({ key: b, label: t(`roles.${b}`) }))}
              />
            )}
            <div className="flex flex-wrap items-end gap-4 pb-1">
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={scoped} onChange={(e) => setScoped(e.target.checked)} />{t('roles.scoped')}</label>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={external} onChange={(e) => setExternal(e.target.checked)} />{t('roles.external')}</label>
            </div>
          </div>
        )}

        <div data-testid="access-grid" className="space-y-3">
          <div className="flex items-center gap-1.5">
            <span className="t-caption">{t('permBoard.liveTitle')}</span>
            <Hint text={t('access.viewOnlyNote')} />
          </div>
          <SeenBoard resources={state.resources} held={heldSet} testId="role-preview" />
          <CapabilityMatrix
            resources={state.resources}
            actions={state.actions}
            grants={locked ? Object.fromEntries(state.resources.map((r) => [r, state.actions])) : grants}
            viewOnly={state.view_only}
            readOnly={locked}
            baseGrants={role?.system ? role.base_grants : undefined}
            onChange={(resource, next) => setGrants((prev) => ({ ...prev, [resource]: next }))}
          />
        </div>

        {!locked && (
          <div className="flex flex-wrap gap-2">
            <Button
              loading={save.isPending}
              disabled={custom && name.trim().length < 2}
              data-testid="access-save-role"
              onClick={() => save.mutate(undefined, { onSuccess: (key) => onDone(key) })}
            >
              {t('common.save')}
            </Button>
            {role?.system && (
              <Button variant="outline" onClick={() => setGrants(role.base_grants)}>{t('access.resetDefaults')}</Button>
            )}
            {role && !role.system && (
              <Button variant="danger" icon={<Trash2 className="size-4" />} disabled={role.users_count > 0} loading={remove.isPending} onClick={() => remove.mutate()} data-testid="access-delete-role">
                {t('common.delete')}
              </Button>
            )}
          </div>
        )}
        {role && !role.system && role.users_count > 0 && <p className="t-caption">{t('access.inUse', { count: role.users_count })}</p>}
      </CardBody>
    </Card>
  )
}

/* ─────────────────────────── Interface ─────────────────────────── */

function InterfaceTab({ state }: { state: AccessState }) {
  const { t } = useTranslation()
  const editable = state.roles.filter((r) => !r.locked)
  const [roleKey, setRoleKey] = useState(editable[0]?.key ?? '')
  const role = state.roles.find((r) => r.key === roleKey)
  const [choices, setChoices] = useState<Record<string, ElementState>>({})

  useEffect(() => {
    setChoices(Object.fromEntries((role?.elements ?? []).map((e) => [e.key, e.state])))
  }, [role])

  const held = useMemo(() => new Set(Object.entries(role?.grants ?? {}).flatMap(([resource, actions]) => actions.map((a) => `${resource}.${a}`))), [role])
  const grouped = useMemo(() => state.kinds.map((kind) => ({ kind, items: state.elements.filter((e) => e.kind === kind) })).filter((g) => g.items.length > 0), [state])

  const save = useMutation({
    mutationFn: () => updateRole(roleKey, { elements: Object.entries(choices).map(([key, s]) => ({ key, state: s })) }),
    ...useSave(),
  })

  if (!role) return null

  return (
    <div className="space-y-4" data-testid="access-interface">
      <div className="flex flex-wrap items-end gap-3">
        <OptionChips
          label={t('access.forRole')}
          testId="interface-role"
          value={roleKey}
          onChange={setRoleKey}
          options={editable.map((r) => ({ key: r.key, label: roleName(r, t) }))}
        />
        <Button loading={save.isPending} onClick={() => save.mutate()} data-testid="interface-save">{t('common.save')}</Button>
      </div>
      <Hint text={t('access.interfaceHint')} />

      {grouped.map(({ kind, items }) => (
        <section key={kind} aria-labelledby={`kind-${kind}`} className="space-y-2">
          <h3 id={`kind-${kind}`} className="t-small font-semibold">{t(`access.kind.${kind}`)}</h3>
          <BoardGrid min="15rem" as="ul" fill>
            {items.map((el) => {
              const available = el.needs.every((p) => held.has(p))
              const choice = choices[el.key]
              const current = choice ?? 'default'
              const label = t(`access.element.${el.key}`)

              return (
                <BoardCard
                  key={el.key}
                  as="li"
                  testId={`element-card-${el.key}`}
                  attrs={{ 'data-state': available ? current : 'missing' }}
                  title={label}
                  tone={!available ? 'neutral' : choice === 'hide' ? 'warn' : choice === 'show' ? 'good' : 'neutral'}
                  badge={!available ? <Badge tone="neutral">{t('access.needsMissing')}</Badge> : undefined}
                  foot={available ? (
                    <OptionChips
                      label={label}
                      testId={`element-${el.key}`}
                      value={current}
                      options={(['default', 'show', 'hide'] as const).map((k) => ({ key: k, label: t(`access.state.${k}`) }))}
                      onChange={(key) => setChoices((prev) => {
                        const next = { ...prev }
                        if (key === 'default') delete next[el.key]; else next[el.key] = key as ElementState

                        return next
                      })}
                    />
                  ) : undefined}
                />
              )
            })}
          </BoardGrid>
        </section>
      ))}
    </div>
  )
}

/* ─────────────────────────── Overrides ─────────────────────────── */

type Layer = 'workspace' | 'project' | 'user'

function OverridesTab({ state, initialUser = '' }: { state: AccessState; initialUser?: string }) {
  const { t } = useTranslation()
  const [layer, setLayer] = useState<Layer>(initialUser ? 'user' : 'workspace')
  const [projectId, setProjectId] = useState('')
  const [userId, setUserId] = useState(initialUser)
  const [roleKey, setRoleKey] = useState('')
  const [rules, setRules] = useState<AccessRule[]>([])
  const [adding, setAdding] = useState(false)
  const projects = useQuery({ ...projectListQuery })
  const users = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers })

  const stored = useMemo<AccessRule[]>(() => {
    if (layer === 'workspace') return state.workspace
    if (layer === 'project') return state.projects.find((p) => p.id === projectId)?.rules.filter((r) => (r.role_key ?? '') === roleKey) ?? []

    return state.users.find((u) => u.id === userId)?.rules ?? []
  }, [layer, projectId, userId, roleKey, state])

  useEffect(() => setRules(stored.map(({ permission, effect }) => ({ permission, effect }))), [stored])

  const labelOf = (permission: string) => {
    if (permission.startsWith('ui:')) {
      const el = state.elements.find((e) => e.key === permission.slice(3))

      return el ? `${t(`access.kind.${el.kind}`)} · ${t(`access.element.${el.key}`)}` : permission
    }
    const [resource, action] = permission.split('.')

    return `${t(`roles.resource.${resource}`, { defaultValue: resource })} · ${t(`roles.action.${action}`, { defaultValue: action })}`
  }

  const target = layer === 'project' ? projectId : layer === 'user' ? userId : 'workspace'
  const save = useMutation({
    mutationFn: () => putRules({
      layer, rules,
      ...(layer === 'project' ? { project_id: projectId, role_key: roleKey || null } : {}),
      ...(layer === 'user' ? { user_id: userId } : {}),
    }),
    ...useSave(),
  })

  const preview = useQuery({
    queryKey: ['access-effective', userId, state],
    queryFn: () => fetchEffective(userId),
    enabled: layer === 'user' && userId !== '',
  })

  return (
    <div className="space-y-4" data-testid="access-overrides">
      <Hint text={t('access.layersHint')} />
      <OptionChips
        label={t('access.layer')}
        testId="override-layer"
        value={layer}
        onChange={(v) => setLayer(v as Layer)}
        options={[
          { key: 'workspace', label: t('access.layerWorkspace') },
          { key: 'project', label: t('access.layerProject') },
          { key: 'user', label: t('access.layerUser') },
        ]}
      />
      {layer === 'project' && (
        <div className="space-y-2">
          <OptionChips label={t('access.project')} testId="override-project" value={projectId} onChange={setProjectId} options={(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))} />
          <OptionChips
            label={t('access.onlyForRole')}
            testId="override-role"
            value={roleKey}
            onChange={setRoleKey}
            options={[{ key: '', label: t('access.allRoles') }, ...state.roles.filter((r) => !r.locked).map((r) => ({ key: r.key, label: roleName(r, t) }))]}
          />
        </div>
      )}
      {layer === 'user' && (
        <OptionChips label={t('access.person')} testId="override-user" value={userId} onChange={setUserId} options={(users.data ?? []).map((u) => ({ key: u.id, label: u.name }))} />
      )}

      {target !== '' && (
        <>
          <BoardGrid min="16rem" as="ul" fill testId="override-rules">
            {rules.map((rule, index) => (
              <BoardCard
                key={`${rule.permission}-${index}`}
                as="li"
                testId={`override-rule-${index}`}
                attrs={{ 'data-effect': rule.effect }}
                title={labelOf(rule.permission)}
                tone={rule.effect === 'allow' ? 'good' : 'bad'}
                foot={(
                  <>
                    <OptionChips
                      label={t('access.effect')}
                      testId={`override-effect-${index}`}
                      value={rule.effect}
                      options={[{ key: 'allow', label: t('access.allow') }, { key: 'deny', label: t('access.deny') }]}
                      onChange={(effect) => setRules((prev) => prev.map((r, i) => (i === index ? { ...r, effect: effect as 'allow' | 'deny' } : r)))}
                    />
                    <Button variant="ghost" size="icon" aria-label={t('common.delete')} icon={<Trash2 className="size-4" />} onClick={() => setRules((prev) => prev.filter((_, i) => i !== index))} />
                  </>
                )}
              />
            ))}
          </BoardGrid>
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" icon={<Plus className="size-4" />} onClick={() => setAdding(true)} data-testid="override-add">{t('access.addRule')}</Button>
            <Button loading={save.isPending} onClick={() => save.mutate()} data-testid="override-save">{t('common.save')}</Button>
          </div>
        </>
      )}

      {layer === 'user' && preview.data && (
        <div data-testid="override-preview">
          <SeenBoard resources={state.resources} held={new Set(preview.data.permissions)} hidden={preview.data.hidden_elements} testId="override-seen" />
        </div>
      )}

      <AddRuleSheet
        open={adding}
        state={state}
        onClose={() => setAdding(false)}
        onAdd={(rule) => { setRules((prev) => (prev.some((r) => r.permission === rule.permission) ? prev.map((r) => (r.permission === rule.permission ? rule : r)) : [...prev, rule])); setAdding(false) }}
      />
    </div>
  )
}

/** A rule is made in three taps: the area, the action or screen part, then allow or deny. No list opens. */
function AddRuleSheet({ open, state, onClose, onAdd }: { open: boolean; state: AccessState; onClose: () => void; onAdd: (rule: AccessRule) => void }) {
  const { t } = useTranslation()
  const [area, setArea] = useState('')
  const [what, setWhat] = useState('')
  const [effect, setEffect] = useState<'allow' | 'deny'>('deny')

  useEffect(() => { if (open) { setArea(''); setWhat(''); setEffect('deny') } }, [open])

  const areas = [
    ...state.resources.map((r) => ({ key: r, label: t(`roles.resource.${r}`, { defaultValue: r }) })),
    { key: 'ui', label: t('access.interfaceArea') },
  ]
  const parts = area === 'ui'
    ? state.elements.map((e) => ({ key: `ui:${e.key}`, label: `${t(`access.kind.${e.kind}`)} · ${t(`access.element.${e.key}`)}` }))
    : area === '' ? [] : state.actions.map((a) => ({ key: `${area}.${a}`, label: t(`roles.action.${a}`, { defaultValue: a }) }))

  return (
    <Sheet
      open={open}
      onClose={onClose}
      title={t('access.addRule')}
      testId="add-rule-sheet"
      doneLabel={t('access.addRule')}
      onDone={() => { if (what) onAdd({ permission: what, effect }) }}
      steps={[
        { key: 'area', title: t('access.ruleArea'), body: <OptionChips label={t('access.ruleArea')} testId="rule-area" value={area} onChange={(k) => { setArea(k); setWhat('') }} options={areas} /> },
        { key: 'what', title: t('access.rulePart'), body: <OptionChips label={t('access.rulePart')} testId="rule-part" value={what} onChange={setWhat} options={parts} /> },
        { key: 'effect', title: t('access.effect'), body: <OptionChips label={t('access.effect')} testId="rule-effect" value={effect} onChange={(k) => setEffect(k as 'allow' | 'deny')} options={[{ key: 'allow', label: t('access.allow') }, { key: 'deny', label: t('access.deny') }]} /> },
      ]}
    />
  )
}
