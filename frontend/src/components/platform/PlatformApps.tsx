import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import {
  AppWindow, BadgeCheck, CalendarClock, Check, Copy, FlaskConical, Gauge, KeyRound, Link2, ListChecks, PlugZap, ShieldCheck, ShieldQuestion, Undo2, Users, type LucideIcon,
} from 'lucide-react'
import { Badge, Button, Card, CardBody, ErrorState, Input, SkeletonCards } from '@/components/ui'
import { Hint } from '@/components/boards/Hint'
import { CapabilityChips } from '@/components/integrations/CapabilityChips'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { apiGet, apiPatch, apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import { formatDate } from '@/lib/format'
import {
  settingLabelKey, type AppCheckCode, type AppKey, type ChecklistKind, type ProviderApp, type WorkspaceState,
} from '@/features/platformApps'

const KIND_ICON: Record<ChecklistKind, LucideIcon> = {
  app: AppWindow, scopes: ShieldCheck, review: BadgeCheck, testmode: FlaskConical, quota: Gauge, lifetime: CalendarClock, redirect: Link2, access: KeyRound,
}

const CHECK_TONE: Record<AppCheckCode, 'success' | 'danger' | 'warning' | 'neutral'> = {
  accepted: 'success', rejected: 'danger', unreachable: 'warning', incomplete: 'warning', unchecked: 'neutral',
}

const STATE_TONE: Record<WorkspaceState, 'success' | 'warning' | 'danger' | 'neutral'> = {
  connected: 'success', reconnect: 'warning', error: 'danger', idle: 'neutral',
}

/** A draft maps a setting to its new text; `null` hands it back to the server's environment. */
type Draft = Record<string, string | null>

/**
 * One screen per provider app, for the platform owner: what to register on the provider's side, the addresses to give
 * it, the keys (write-only: an app id shows only its last four characters, a secret only that it is set), a check that
 * calls nothing but a token endpoint, and which workspaces connected through it.
 */
export function PlatformApps() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [picked, setPicked] = useState<string | null>(null)
  const [draft, setDraft] = useState<Draft>({})

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-oauth-apps'],
    queryFn: () => apiGet<{ providers: ProviderApp[] }>('/super-admin/oauth-apps').then((r) => r.providers),
  })

  const save = useMutation({
    mutationFn: (values: Draft) => apiPatch('/super-admin/settings', { values }),
    onSuccess: async () => {
      setDraft({})
      await Promise.all([queryClient.invalidateQueries({ queryKey: ['platform-oauth-apps'] }), queryClient.invalidateQueries({ queryKey: ['platform-settings'] })])
      toast(t('platformAdmin.settings.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const test = useMutation({
    mutationFn: (provider: string) => apiPost<{ result: { code: AppCheckCode }; providers: ProviderApp[] }>(`/super-admin/oauth-apps/${provider}/test`),
    onSuccess: (reply) => {
      queryClient.setQueryData(['platform-oauth-apps'], reply.providers)
      toast(t(`platformAdmin.settings.check.${reply.result.code}`), reply.result.code === 'accepted' ? 'success' : 'info')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <SkeletonCards count={3} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const current = data.find((p) => p.provider === picked) ?? data[0]
  const choose = (provider: string) => { setPicked(provider); setDraft({}) }

  return (
    <div className="space-y-3" data-testid="platform-apps">
      <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5" role="radiogroup" aria-label={t('platformAdmin.apps.title')} data-testid="app-picker">
        {data.map((app) => (
          <ProviderTile key={app.provider} app={app} active={app.provider === current.provider} onPick={() => choose(app.provider)} />
        ))}
      </div>

      <ProviderScreen
        key={current.provider}
        app={current}
        draft={draft}
        setDraft={setDraft}
        saving={save.isPending}
        testing={test.isPending}
        onSave={() => save.mutate(draft)}
        onTest={() => test.mutate(current.provider)}
      />
    </div>
  )
}

function tileTone(app: ProviderApp): 'success' | 'warning' | 'neutral' {
  if (app.per_workspace) return 'neutral'
  return app.ready ? 'success' : 'warning'
}

function ProviderTile({ app, active, onPick }: { app: ProviderApp; active: boolean; onPick: () => void }) {
  const { t } = useTranslation()
  const tone = tileTone(app)
  const trouble = app.workspaces.reconnect + app.workspaces.error

  return (
    <button
      type="button"
      role="radio"
      aria-checked={active}
      onClick={onPick}
      data-testid={`app-tile-${app.provider}`}
      className={cn(
        'pressable flex min-w-0 items-center gap-2 rounded-[var(--radius-lg)] border p-2 text-start',
        active ? 'border-[var(--brand)] bg-[var(--brand-soft)]' : 'border-[var(--color-line)] bg-[var(--color-surface)]',
      )}
    >
      <ProviderMark provider={app.mark} size="sm" />
      <span className="min-w-0 flex-1">
        <span className="block truncate text-[0.875rem] font-semibold">{t(`platformAdmin.apps.names.${app.provider}`)}</span>
        <span className="flex items-center gap-1.5 text-[0.75rem] text-[var(--color-ink-muted)]">
          <span className={cn('size-2 rounded-full', tone === 'success' ? 'bg-[var(--color-success)]' : tone === 'warning' ? 'bg-[var(--color-warning)]' : 'bg-[var(--color-ink-subtle)]')} aria-hidden />
          <Users className="size-3" aria-hidden />
          <span dir="ltr">{app.workspaces.connected}/{app.workspaces.total}</span>
          {trouble > 0 && <span className="font-semibold text-[var(--color-warning)]" dir="ltr">!{trouble}</span>}
        </span>
      </span>
    </button>
  )
}

interface ScreenProps {
  app: ProviderApp
  draft: Draft
  setDraft: (next: Draft | ((current: Draft) => Draft)) => void
  saving: boolean
  testing: boolean
  onSave: () => void
  onTest: () => void
}

function ProviderScreen({ app, draft, setDraft, saving, testing, onSave, onTest }: ScreenProps) {
  const { t } = useTranslation()
  const dirty = Object.keys(draft).length
  const name = t(`platformAdmin.apps.names.${app.provider}`)

  return (
    <div className="space-y-3" data-testid={`app-screen-${app.provider}`}>
      <Card>
        <CardBody className="flex flex-wrap items-center gap-2">
          <ProviderMark provider={app.mark} />
          <h2 className="me-1 text-[1.0625rem] font-bold">{name}</h2>
          {app.per_workspace ? (
            <Badge tone="info">{t('platformAdmin.apps.perWorkspace')}</Badge>
          ) : (
            <Badge tone={app.ready ? 'success' : 'warning'} testId="app-keys-state">
              {app.ready ? t('platformAdmin.settings.keysComplete') : t('platformAdmin.settings.keysMissing', { count: app.missing.length })}
            </Badge>
          )}
          {app.last_check && <Badge tone={CHECK_TONE[app.last_check.code]} testId="app-last-check">{t(`platformAdmin.settings.check.${app.last_check.code}`)}</Badge>}
          <span className="flex-1" />
          {app.capabilities && <CapabilityChips row={app.capabilities} />}
          {!app.per_workspace && (
            app.testable ? (
              <Button size="sm" variant="outline" icon={<PlugZap className="size-4" />} loading={testing} disabled={!app.ready || dirty > 0} onClick={onTest} data-testid="app-test">
                {t('platformAdmin.settings.test')}
              </Button>
            ) : (
              <Badge tone="neutral" testId="app-untestable"><ShieldQuestion className="me-1 inline size-3.5" aria-hidden />{t('platformAdmin.settings.check.unchecked')}</Badge>
            )
          )}
        </CardBody>
      </Card>

      <div className="grid gap-3 md:grid-cols-2">
        {!app.per_workspace && <KeysCard app={app} draft={draft} setDraft={setDraft} saving={saving} onSave={onSave} />}
        {!app.per_workspace && <AddressesCard app={app} />}
        <ChecklistCard app={app} />
        <ActionsCard app={app} />
        <WorkspacesCard app={app} className="md:col-span-2" />
      </div>
    </div>
  )
}

function KeysCard({ app, draft, setDraft, saving, onSave }: Pick<ScreenProps, 'app' | 'draft' | 'setDraft' | 'saving' | 'onSave'>) {
  const { t } = useTranslation()
  const dirty = Object.keys(draft).length
  const set = (key: string, value: string | null) => setDraft((current) => ({ ...current, [key]: value }))
  const undo = (key: string) => setDraft((current) => Object.fromEntries(Object.entries(current).filter(([k]) => k !== key)))

  return (
    <Card data-testid="app-keys">
      <CardBody className="space-y-3">
        <p className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><KeyRound className="size-4" aria-hidden />{t('platformAdmin.apps.keys')}</p>
        {app.keys.map((row) => (
          <KeyField key={row.key} row={row} draft={draft} set={set} undo={undo} />
        ))}
        <div className="flex justify-end gap-2">
          <Button size="sm" variant="ghost" disabled={dirty === 0 || saving} onClick={() => setDraft({})}>{t('platformAdmin.settings.discard')}</Button>
          <Button size="sm" disabled={dirty === 0} loading={saving} onClick={onSave} data-testid="settings-save">{t('platformAdmin.settings.save')}</Button>
        </div>
      </CardBody>
    </Card>
  )
}

function KeyField({ row, draft, set, undo }: { row: AppKey; draft: Draft; set: (key: string, value: string | null) => void; undo: (key: string) => void }) {
  const { t } = useTranslation()
  const id = settingLabelKey(row.key)
  const label = t(`platformAdmin.apps.keyNames.${id}`)
  const pending = row.key in draft
  const cleared = pending && draft[row.key] === null
  const write = row.type === 'secret' || row.mask !== null
  const configured = cleared ? row.source === 'server' : row.configured
  const typed = pending && typeof draft[row.key] === 'string' ? (draft[row.key] as string) : null

  return (
    <div className={cn('space-y-1', pending && 'rounded-[var(--radius-md)] ring-1 ring-[var(--brand)] ring-offset-4 ring-offset-[var(--color-surface)]')} data-testid={`setting-${id}`}>
      <div className="flex items-center justify-between gap-2">
        <span className="flex min-w-0 items-center gap-1 text-[0.875rem] font-semibold">
          <span className="truncate">{label}</span>
          {row.required && <span className="text-[var(--color-danger)]" aria-hidden>*</span>}
        </span>
        <span className="flex shrink-0 items-center gap-1.5">
          <Badge tone={configured ? (row.source === 'console' && !cleared ? 'success' : 'info') : 'neutral'}>
            {configured ? (write ? t('platformAdmin.settings.secretSet') : t(`platformAdmin.settings.${row.source}`)) : t('platformAdmin.settings.unset')}
          </Badge>
          {(row.source === 'console' && !cleared) || pending ? (
            <Button size="sm" variant="ghost" icon={<Undo2 className="size-4" />} onClick={() => (pending ? undo(row.key) : set(row.key, null))} data-testid={`setting-reset-${id}`}>
              {pending ? t('platformAdmin.settings.discard') : t('platformAdmin.settings.toServer')}
            </Button>
          ) : null}
        </span>
      </div>
      <Input
        aria-label={label}
        dir="ltr"
        type={row.type === 'secret' ? 'password' : 'text'}
        autoComplete="off"
        // An id shows only its mask and a secret only a dotted placeholder: neither is ever filled in from the server.
        placeholder={row.mask ?? (row.type === 'secret' && row.configured ? '••••••••' : undefined)}
        value={cleared ? '' : typed ?? (write ? '' : String(row.value ?? ''))}
        onChange={(event) => set(row.key, event.target.value)}
        data-testid={`setting-input-${id}`}
      />
    </div>
  )
}

function CopyRow({ url }: { url: string }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const [done, setDone] = useState(false)

  return (
    <div className="flex items-center gap-2">
      <code className="min-w-0 flex-1 truncate rounded-md bg-[var(--color-surface-sunken)] p-2 text-[0.8125rem]" dir="ltr" title={url}>{url}</code>
      <Button
        size="sm"
        variant="outline"
        aria-label={t('platformAdmin.settings.copy')}
        icon={done ? <Check className="size-4" /> : <Copy className="size-4" />}
        onClick={() => void navigator.clipboard.writeText(url).then(() => { setDone(true); toast(t('common.saved'), 'success'); setTimeout(() => setDone(false), 1500) })}
      />
    </div>
  )
}

function AddressesCard({ app }: { app: ProviderApp }) {
  const { t } = useTranslation()
  const groups = Object.entries(app.addresses)

  return (
    <Card data-testid="app-addresses">
      <CardBody className="space-y-3">
        <p className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><Link2 className="size-4" aria-hidden />{t('platformAdmin.apps.addresses')}<Hint text={t('platformAdmin.apps.addressesHint')} /></p>
        {groups.map(([kind, urls]) => (
          <div key={kind} className="space-y-1.5" data-testid={`addresses-${kind}`}>
            <p className="t-caption">{t(`platformAdmin.apps.address.${kind}`)}</p>
            {urls.map((url) => <CopyRow key={url} url={url} />)}
          </div>
        ))}
      </CardBody>
    </Card>
  )
}

function ChecklistCard({ app }: { app: ProviderApp }) {
  const { t } = useTranslation()

  return (
    <Card data-testid="app-checklist">
      <CardBody className="space-y-2">
        <p className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><ListChecks className="size-4" aria-hidden />{t('platformAdmin.apps.checklist')}</p>
        <ul className="space-y-1.5">
          {app.checklist.map((line) => {
            const Icon = KIND_ICON[line.kind]

            return (
              <li key={line.key} className="flex items-start gap-2 text-[0.875rem]" data-testid={`line-${line.key}`}>
                <span title={t(`platformAdmin.apps.kind.${line.kind}`)} className="mt-0.5 grid size-6 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[var(--brand)]">
                  <Icon className="size-3.5" aria-hidden />
                </span>
                <span className="min-w-0 flex-1">{t(`platformAdmin.apps.lines.${line.key}`)}</span>
                {line.verify && <Badge tone="warning" testId="verify-chip">{t('platformAdmin.apps.verify')}</Badge>}
              </li>
            )
          })}
        </ul>
      </CardBody>
    </Card>
  )
}

function ActionsCard({ app }: { app: ProviderApp }) {
  const { t } = useTranslation()

  return (
    <Card data-testid="app-owner-actions">
      <CardBody className="space-y-2">
        <p className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><ShieldCheck className="size-4" aria-hidden />{t('platformAdmin.apps.once')}</p>
        {app.owner_actions.length === 0 ? (
          <p className="text-[0.875rem] text-[var(--color-ink-muted)]">{t('platformAdmin.apps.onceNone')}</p>
        ) : (
          <ol className="space-y-1.5">
            {app.owner_actions.map((action, index) => (
              <li key={action} className="flex items-start gap-2 text-[0.875rem]">
                <span className="grid size-6 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[0.75rem] font-bold" dir="ltr">{index + 1}</span>
                <span className="min-w-0 flex-1">{t(`platformAdmin.apps.owner.${action}`)}</span>
              </li>
            ))}
          </ol>
        )}
      </CardBody>
    </Card>
  )
}

function WorkspacesCard({ app, className }: { app: ProviderApp; className?: string }) {
  const { t } = useTranslation()
  const w = app.workspaces

  return (
    <Card className={className} data-testid="app-workspaces">
      <CardBody className="space-y-2">
        <div className="flex flex-wrap items-center gap-2">
          <p className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><Users className="size-4" aria-hidden />{t('platformAdmin.apps.workspaces')}</p>
          <span className="flex-1" />
          <Badge tone="success">{t('platformAdmin.apps.state.connected')} <span dir="ltr">{w.connected}</span></Badge>
          <Badge tone={w.reconnect ? 'warning' : 'neutral'}>{t('platformAdmin.apps.state.reconnect')} <span dir="ltr">{w.reconnect}</span></Badge>
          <Badge tone={w.error ? 'danger' : 'neutral'}>{t('platformAdmin.apps.state.error')} <span dir="ltr">{w.error}</span></Badge>
        </div>
        {w.workspaces.length === 0 ? (
          <p className="text-[0.875rem] text-[var(--color-ink-muted)]">{t('platformAdmin.apps.noWorkspaces')}</p>
        ) : (
          <div className="grid gap-1.5 sm:grid-cols-2 lg:grid-cols-4">
            {w.workspaces.map((row) => (
              <div key={row.name} className="flex min-w-0 items-center gap-2 rounded-[var(--radius-md)] bg-[var(--color-surface-sunken)] p-2" data-testid="app-workspace">
                <span className="min-w-0 flex-1 truncate text-[0.875rem] font-medium" title={row.name}>{row.name}</span>
                <Badge tone={STATE_TONE[row.state]}>{t(`platformAdmin.apps.state.${row.state}`)}</Badge>
                {row.at && <span className="hidden text-[0.75rem] text-[var(--color-ink-subtle)] xl:inline">{formatDate(row.at)}</span>}
              </div>
            ))}
          </div>
        )}
      </CardBody>
    </Card>
  )
}
