import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import {
  AppWindow, BadgeCheck, Sparkles, CalendarClock, Check, Copy, FlaskConical, Gauge, History, KeyRound, Link2, ListChecks, Mail, PlugZap, ShieldCheck, ShieldQuestion, TriangleAlert, Undo2, Users, type LucideIcon,
} from 'lucide-react'
import { Badge, Button, Card, CardBody, Drawer, ErrorState, Input, SkeletonCards } from '@/components/ui'
import { Hint } from '@/components/boards/Hint'
import { OptionChips } from '@/components/boards/FilterChips'
import { StateFlowCard, StateRibbon } from '@/components/status'
import { fromApp, fromProvider, type ConnState } from '@/features/connState'
import { CapabilityChips } from '@/components/integrations/CapabilityChips'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { apiGet, apiPatch, apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import { formatDate, formatRelative } from '@/lib/format'
import {
  settingLabelKey, type AppCheckCode, type AppKey, type AppState, type ChecklistKind, type PlatformService, type ProviderApp, type WorkspaceState,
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

const STATE_BADGE: Record<AppState, 'success' | 'warning' | 'info' | 'neutral'> = {
  missing: 'warning', awaiting_review: 'info', ready: 'success', per_workspace: 'neutral',
}

/** One word for where a provider app stands: the console's status when it has one, else the app's own state. */
export const appState = (app: ProviderApp): ConnState => (app.status ? fromProvider(app.status) : fromApp(app.state))
export const serviceState = (service: PlatformService): ConnState => (service.status ? fromProvider(service.status) : fromApp(service.state))

interface Overview { providers: ProviderApp[]; services: PlatformService[] }

/** A draft maps a setting to its new text; `null` hands it back to the server's environment. */
type Draft = Record<string, string | null>

/**
 * One screen per provider app, for the platform owner: what to register on the provider's side, the addresses to give
 * it, the keys (write-only: an app id shows only its last four characters, a secret only that it is set), a check that
 * calls nothing but a token endpoint, and which workspaces connected through it.
 */
export function PlatformApps() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [picked, setPicked] = useState<string | null>(null)
  const [stateFilter, setStateFilter] = useState<ConnState | ''>('')
  const [draft, setDraft] = useState<Draft>({})

  const { data: overview, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-oauth-apps'],
    queryFn: () => apiGet<Overview>('/super-admin/oauth-apps'),
  })
  const data = overview?.providers
  const services = overview?.services ?? []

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
    mutationFn: (provider: string) => apiPost<{ result: { code: AppCheckCode } } & Overview>(`/super-admin/oauth-apps/${provider}/test`),
    onSuccess: (reply) => {
      queryClient.setQueryData(['platform-oauth-apps'], { providers: reply.providers, services: reply.services })
      toast(t(`platformAdmin.settings.check.${reply.result.code}`), reply.result.code === 'accepted' ? 'success' : 'info')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <SkeletonCards count={3} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const service = services.find((x) => x.service === picked)
  const current = data.find((p) => p.provider === picked)
  const choose = (key: string | null) => { setPicked(key); setDraft({}) }
  const dateLocale = i18n.language

  return (
    <div className="space-y-3" data-testid="platform-apps">
      <StateRibbon states={[...data.map(appState), ...services.map(serviceState)]} value={stateFilter} onChange={setStateFilter} testId="apps-ribbon" />

      <ul className="grid min-w-0 gap-2 md:grid-cols-2 xl:grid-cols-3" data-testid="app-picker">
        {data.filter((app) => !stateFilter || appState(app) === stateFilter).map((app) => (
          <AppCard key={app.provider} app={app} onOpen={() => choose(app.provider)} locale={dateLocale} />
        ))}
        {services.filter((x) => !stateFilter || serviceState(x) === stateFilter).map((x) => <ServiceCard key={x.service} service={x} onOpen={() => choose(x.service)} />)}
      </ul>

      <Drawer
        open={Boolean(service || current)}
        onClose={() => choose(null)}
        size="lg"
        title={service ? t(`platformAdmin.apps.services.${service.service}`) : current ? t(`platformAdmin.apps.names.${current.provider}`) : ''}
        testId="app-drawer"
      >
        {service ? (
          <ServiceScreen key={service.service} service={service} draft={draft} setDraft={setDraft} saving={save.isPending} onSave={() => save.mutate(draft)} />
        ) : current ? (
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
        ) : null}
      </Drawer>
    </div>
  )
}

/**
 * One app of the catalogue as a card in the card logic: its mark, where it stands, what is true (who is connected
 * through it and how its last check went) and what is needed (keys, or the provider's approval), then one button that
 * opens the drawer with the checklist, the addresses, the write-only keys and the rotation record.
 */
function AppCard({ app, onOpen, locale }: { app: ProviderApp; onOpen: () => void; locale: string }) {
  const { t } = useTranslation()
  const state = appState(app)
  const trouble = app.workspaces.reconnect + app.workspaces.error
  const need = app.missing.length > 0 ? t('platformAdmin.svc.missingKeys', { count: app.missing.length })
    : state === 'awaiting_provider_approval' ? t('connState.awaiting_provider_approval')
      : trouble > 0 ? t('platformAdmin.svc.adsTrouble', { count: trouble }) : undefined

  return (
    <StateFlowCard
      state={state}
      testId={`app-card-${app.provider}`}
      mark={<ProviderMark provider={app.mark} />}
      title={t(`platformAdmin.apps.names.${app.provider}`)}
      onOpen={onOpen}
      happened={{
        icon: Users,
        text: app.last_check ? t(`platformAdmin.settings.check.${app.last_check.code}`) : t('platformAdmin.svc.noCheck'),
        value: `${app.workspaces.connected}/${app.workspaces.total}`,
      }}
      required={need ? { text: need } : undefined}
      foot={
        <>
          <Button size="sm" variant={state === 'connected' ? 'outline' : 'primary'} onClick={onOpen} data-testid={`app-tile-${app.provider}`}>{t('platformAdmin.apps.open')}</Button>
          {app.last_check && <span className="ms-auto text-[0.75rem] text-[var(--color-ink-muted)]">{formatRelative(app.last_check.at, locale)}</span>}
        </>
      }
    />
  )
}

function ServiceCard({ service, onOpen }: { service: PlatformService; onOpen: () => void }) {
  const { t } = useTranslation()
  const state = serviceState(service)

  return (
    <StateFlowCard
      state={state}
      testId={`app-card-${service.service}`}
      mark={<span className="grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]">{service.service === 'ai' ? <Sparkles className="size-4" aria-hidden /> : <Mail className="size-4" aria-hidden />}</span>}
      title={t(`platformAdmin.apps.services.${service.service}`)}
      onOpen={onOpen}
      happened={{ text: service.usage ? t('platformAdmin.svc.aiWhat', { calls: service.usage.calls, workspaces: service.usage.workspaces }) : t('platformAdmin.svc.mailWhat') }}
      required={service.missing.length > 0 ? { text: t('platformAdmin.svc.missingKeys', { count: service.missing.length }) } : undefined}
      foot={<Button size="sm" variant={state === 'connected' ? 'outline' : 'primary'} onClick={onOpen} data-testid={`app-tile-${service.service}`}>{t('platformAdmin.apps.open')}</Button>}
    />
  )
}

function ServiceScreen({ service, draft, setDraft, saving, onSave }: { service: PlatformService; draft: Draft; setDraft: ScreenProps['setDraft']; saving: boolean; onSave: () => void }) {
  const { t } = useTranslation()

  return (
    <div className="space-y-3" data-testid={`app-screen-${service.service}`}>
      <Card>
        <CardBody className="flex flex-wrap items-center gap-2">
          <h2 className="me-1 text-[1.0625rem] font-bold">{t(`platformAdmin.apps.services.${service.service}`)}</h2>
          <Hint text={t(`platformAdmin.apps.services.${service.service}Hint`)} />
          <Badge tone={STATE_BADGE[service.state]} testId="app-keys-state">{service.status ? t(`platformAdmin.apps.statusWord.${service.status}`) : t(`platformAdmin.apps.stateWord.${service.state}`)}</Badge>
          {service.usage && <span className="text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="ai-usage">{t('platformAdmin.apps.services.aiUsage', { calls: service.usage.calls, workspaces: service.usage.workspaces })}</span>}
        </CardBody>
      </Card>
      <KeysCard keys={service.keys} draft={draft} setDraft={setDraft} saving={saving} onSave={onSave} />
    </div>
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
            <span title={t(`platformAdmin.apps.stateHint.${app.state}`)}>
              <Badge tone={STATE_BADGE[app.state]} testId="app-keys-state">
                {t(`platformAdmin.apps.stateWord.${app.state}`)}{app.state === 'missing' && app.missing.length > 0 && <span dir="ltr"> · {app.missing.length}</span>}
              </Badge>
            </span>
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
        {!app.per_workspace && <KeysCard keys={app.keys} review={app.review} draft={draft} setDraft={setDraft} saving={saving} onSave={onSave} />}
        {!app.per_workspace && <AddressesCard app={app} />}
        <ChecklistCard app={app} />
        <ActionsCard app={app} />
        {!app.per_workspace && <RotationsCard app={app} />}
        <WorkspacesCard app={app} className={app.per_workspace ? 'md:col-span-2' : undefined} />
      </div>
    </div>
  )
}

function KeysCard({ keys, review, draft, setDraft, saving, onSave }: { keys: AppKey[]; review?: ProviderApp['review']; draft: Draft; setDraft: ScreenProps['setDraft']; saving: boolean; onSave: () => void }) {
  const { t } = useTranslation()
  const dirty = Object.keys(draft).length
  const set = (key: string, value: string | null) => setDraft((current) => ({ ...current, [key]: value }))
  const undo = (key: string) => setDraft((current) => Object.fromEntries(Object.entries(current).filter(([k]) => k !== key)))

  return (
    <Card data-testid="app-keys">
      <CardBody className="space-y-3">
        <p className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><KeyRound className="size-4" aria-hidden />{t('platformAdmin.apps.keys')}</p>
        {keys.map((row) => (
          <KeyField key={row.key} row={row} draft={draft} set={set} undo={undo} />
        ))}
        {review && <ReviewChips review={review} draft={draft} set={set} />}
        <div className="flex justify-end gap-2">
          <Button size="sm" variant="ghost" disabled={dirty === 0 || saving} onClick={() => setDraft({})}>{t('platformAdmin.settings.discard')}</Button>
          <Button size="sm" disabled={dirty === 0} loading={saving} onClick={onSave} data-testid="settings-save">{t('platformAdmin.settings.save')}</Button>
        </div>
      </CardBody>
    </Card>
  )
}

/** Where the provider's own review stands: the owner's word, written like any other setting and saved with them. */
function ReviewChips({ review, draft, set }: { review: NonNullable<ProviderApp['review']>; draft: Draft; set: (key: string, value: string | null) => void }) {
  const { t } = useTranslation()
  const value = review.key in draft ? (draft[review.key] ?? '') : (review.value ?? '')

  return (
    <div className="space-y-1" data-testid="app-review">
      <span className="flex items-center gap-1 text-[0.875rem] font-semibold"><BadgeCheck className="size-4" aria-hidden />{t('platformAdmin.apps.review.label')}</span>
      <OptionChips
        label={t('platformAdmin.apps.review.label')}
        testId="app-review-chips"
        value={value}
        onChange={(next) => set(review.key, next === '' ? null : next)}
        options={[
          { key: '', label: t('platformAdmin.apps.review.none') },
          { key: 'submitted', label: t('platformAdmin.apps.review.submitted') },
          { key: 'approved', label: t('platformAdmin.apps.review.approved') },
        ]}
      />
    </div>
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
      {row.type === 'bool' ? (
        <OptionChips
          label={label}
          testId={`setting-input-${id}`}
          value={(typed ?? (row.value === true ? '1' : '0')) === '1' || typed === 'true' ? '1' : '0'}
          onChange={(next) => set(row.key, next)}
          options={[{ key: '0', label: t('platformAdmin.settings.off') }, { key: '1', label: t('platformAdmin.settings.on') }]}
        />
      ) : (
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
      )}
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

function RotationsCard({ app }: { app: ProviderApp }) {
  const { t, i18n } = useTranslation()

  return (
    <Card data-testid="app-rotations">
      <CardBody className="space-y-2">
        <p className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><History className="size-4" aria-hidden />{t('platformAdmin.apps.rotated')}</p>
        {app.rotations.length === 0 ? (
          <p className="text-[0.875rem] text-[var(--color-ink-muted)]">{t('platformAdmin.apps.rotatedNone')}</p>
        ) : (
          <ul className="space-y-1.5">
            {app.rotations.map((r) => (
              <li key={r.at} className="flex flex-wrap items-center gap-1.5 text-[0.875rem]" data-testid="app-rotation">
                <span className="text-[var(--color-ink-muted)]">{formatRelative(r.at, i18n.language)}</span>
                {r.by && <span className="min-w-0 max-w-32 truncate font-medium" title={r.by}>{r.by}</span>}
                {r.keys.map((k) => <Badge key={k} tone="neutral">{t(`platformAdmin.apps.keyNames.${settingLabelKey(k)}`)}</Badge>)}
                {r.reapproved > 0 && <Badge tone="warning">{t('platformAdmin.apps.reapproved', { count: r.reapproved })}</Badge>}
              </li>
            ))}
          </ul>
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
        {w.last_error && (
          <p className="flex items-center gap-1.5 rounded-[var(--radius-md)] bg-[var(--color-danger-soft)] px-2.5 py-1.5 text-[0.8125rem] text-[var(--color-danger)]" data-testid="app-last-error">
            <TriangleAlert className="size-3.5 shrink-0" aria-hidden />
            <span className="shrink-0 font-semibold" title={t('platformAdmin.apps.lastError')}>{w.last_error.workspace}</span>
            <span className="min-w-0 flex-1 truncate" dir="auto" title={w.last_error.text}>{w.last_error.text}</span>
          </p>
        )}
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
