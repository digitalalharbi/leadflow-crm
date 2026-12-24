import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  AlertTriangle, ArrowDownToLine, ArrowUpFromLine, Briefcase, CalendarClock, CheckCircle2, Clock, GitBranch, Ghost, LayoutTemplate,
  KeyRound, Link2, Mail, Megaphone, MessageCircle, Music2, Pause, Phone, Play, RefreshCw, RotateCcw, Search, Send, Sheet, ShieldCheck, TimerReset, Webhook,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards/FilterChips'
import { Button, Drawer, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { RUNG_COLOR, type HealthRow } from '@/components/integrations/IntegrationGrid'
import { INTEGRATION_STATES, isProven } from '@/features/integrationState'
import {
  hubFailuresQuery, hubQuery, retryFailures, retryableOf, setSourceActive, testConnection,
  type FailureGroup, type HubChannel, type HubFailure, type HubStatus, type HubTone,
} from '@/features/integrationHub'
import { useHealthRows } from '@/components/integrations/IntegrationStatusStrip'
import { useApiError } from '@/hooks/useApiError'
import { useStalled } from '@/hooks/useStalled'
import { useUi } from '@/stores/ui'
import { apiPost } from '@/lib/api'
import { cn } from '@/lib/cn'
import { formatLastSeen, formatNumber } from '@/lib/format'

const ICON: Record<string, LucideIcon> = {
  meta: Megaphone, tiktok: Music2, google_ads: Search, snapchat: Ghost, linkedin: Briefcase, generic_webhook: Webhook,
  google_sheets: Sheet, whatsapp: MessageCircle, email: Mail, calls: Phone, github: GitBranch, landing_form: LayoutTemplate, webhook_out: Send,
}

/** One state colour per card: the same four across the board, so it reads before a word does. */
const TONE_COLOR: Record<HubTone, string> = {
  ok: 'var(--color-success)',
  warn: 'var(--color-warning)',
  error: 'var(--color-danger)',
  idle: 'var(--color-border-strong)',
  paused: 'var(--color-ink-subtle)',
}

/** The status word's colour: the same four as the card, so the chip and the stripe never disagree. */
const STATUS_COLOR: Record<HubStatus, string> = {
  connected: 'var(--color-success)',
  expiring: 'var(--color-warning)',
  awaiting_credentials: 'var(--color-warning)',
  failing: 'var(--color-danger)',
  backing_off: 'var(--color-danger)',
  reconnect: 'var(--color-danger)',
  idle: 'var(--color-ink-subtle)',
  paused: 'var(--color-ink-subtle)',
}

const GROUP_COLOR: Record<FailureGroup, string> = {
  auth: 'var(--color-danger)',
  limit: 'var(--color-warning)',
  network: 'var(--chart-1)',
  data: 'var(--chart-3, var(--color-warning))',
  other: 'var(--color-ink-subtle)',
}

/** The last card of seven across takes what the row has left, so no row ends in an empty cell (keyed by the remainder). */
const LAST_SPAN: Record<number, string> = { 1: 'xl:col-span-7', 2: 'xl:col-span-6', 3: 'xl:col-span-5', 4: 'xl:col-span-4', 5: 'xl:col-span-3', 6: 'xl:col-span-2' }
const GROUPS: FailureGroup[] = ['auth', 'limit', 'network', 'data', 'other']

/**
 * Every channel on one board: how it is doing in one colour, what came in and went out, what failed,
 * when it last ran and runs next, and the one thing to press. The failures open in a drawer with a
 * retry per item and for the lot. It reads the same health the old grid read and the same server
 * paths each channel's own screen uses; it replaces the strip and the grid, it adds no second state.
 */
export function IntegrationHub({ onConfigure }: { onConfigure: (key: string) => void }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [drawer, setDrawer] = useState<{ channel: string } | null>(null)

  const hub = useQuery(hubQuery)
  const failuresQuery = useQuery(hubFailuresQuery)
  const { data: health } = useHealthRows()
  const stalled = useStalled(hub.isLoading)

  const refresh = () => queryClient.invalidateQueries({ queryKey: ['integration-hub'] }).then(() => queryClient.invalidateQueries({ queryKey: ['integration-health'] }))

  const retry = useMutation({
    mutationFn: retryFailures,
    onSuccess: ({ results }) => {
      const ok = results.filter((r) => r.ok).length
      toast(t('ihub.retried', { ok, n: results.length }), ok === results.length ? 'success' : 'error')
      void refresh()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const syncSheets = useMutation({
    mutationFn: () => apiPost('/integrations/sync', {}),
    onSuccess: () => { toast(t('ihub.retryQueued'), 'success'); void refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const test = useMutation({
    mutationFn: testConnection,
    onSuccess: (ok) => { toast(t(ok ? 'ihub.testOk' : 'ihub.testFailed'), ok ? 'success' : 'error'); void refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const toggle = useMutation({
    mutationFn: ({ uuid, active }: { uuid: string; active: boolean }) => setSourceActive(uuid, active),
    onSuccess: (_, { active }) => { toast(t(active ? 'ihub.resumed' : 'ihub.paused'), 'success'); void refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const channels = hub.data?.channels
  const failures = failuresQuery.data?.failures ?? []
  const healthByKey = useMemo(() => new Map((health?.integrations ?? []).map((row: HealthRow) => [row.key, row])), [health])

  if (channels === undefined) {
    return hub.isError || stalled
      ? <ErrorState className="py-6" message={hub.isError ? translateError(hub.error) : t('automation.slow')} onRetry={() => void hub.refetch()} />
      : <Skeleton className="h-56" />
  }

  const failedTotal = hub.data?.failed_total ?? 0
  const ladder = INTEGRATION_STATES.map((state) => ({ state, count: channels.filter((c) => c.state === state).length })).filter((s) => s.count > 0)

  /** The card's one action. A channel with rows to retry retries those; a sheet asks all sheets; a source pulls. */
  function act(channel: HubChannel) {
    if (channel.action === 'connect' || channel.action === 'reconnect') return onConfigure(channel.key)
    if (channel.action === 'test') return test.mutate(channel)
    if (channel.action === 'resume' && channel.integration_id) return toggle.mutate({ uuid: channel.integration_id, active: true })
    if (channel.action !== 'retry') return

    const ids = retryableOf(failures, channel.key).map((f) => f.id)

    if (ids.length > 0) return retry.mutate(ids)
    if (channel.key === 'google_sheets') return syncSheets.mutate()
    if (channel.integration_id) retry.mutate([`integration:${channel.integration_id}`])
  }

  return (
    <div className="space-y-2" data-testid="integration-hub">
      <div className="rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2" data-testid="integrations-status-strip">
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5">
          <Figure icon={<Link2 className="size-4" />} tip={t('health.configuredCount')} value={`${channels.filter((c) => c.tone !== 'idle').length}/${channels.length}`} testId="strip-connected" />
          <Figure icon={<CheckCircle2 className="size-4" />} tip={t('health.verifiedCount')} value={String(channels.filter((c) => isProven(c.state ?? undefined)).length)} testId="strip-proven" />
          <Figure
            icon={<Clock className="size-4" />}
            tip={t('health.lastSync')}
            value={formatLastSeen(channels.map((c) => c.last_sync_at).filter(Boolean).toSorted().at(-1), i18n.language)}
            testId="strip-last-sync"
          />

          <ul className="flex flex-wrap gap-x-3 gap-y-0.5" data-testid="ladder-legend">
            {ladder.map(({ state, count }) => (
              <li key={state} className="flex items-center gap-1.5 text-[0.875rem] text-[var(--color-ink-muted)]">
                <span aria-hidden className="size-2 rounded-full" style={{ background: RUNG_COLOR[state] }} />
                {t(`integrationState.${state}`)}
                <span className="font-semibold tabular-nums text-[var(--color-ink)]">{count}</span>
              </li>
            ))}
          </ul>

          <div className="ms-auto flex items-center gap-1.5" data-testid="strip-attention">
            {failedTotal === 0 ? (
              <span className="t-small flex items-center gap-1.5 text-[var(--color-success)]"><CheckCircle2 className="size-4" aria-hidden />{t('ihub.allGood')}</span>
            ) : (
              <Button size="sm" variant="outline" icon={<AlertTriangle className="size-4 text-[var(--color-danger)]" />} onClick={() => setDrawer({ channel: '' })} data-testid="open-failures">
                {t('ihub.failures')} <span className="tabular-nums">{formatNumber(failedTotal)}</span>
              </Button>
            )}
          </div>
        </div>

        <div className="mt-1.5 flex h-1.5 w-full gap-0.5 overflow-hidden rounded-full" role="img" aria-label={t('health.ribbon')} data-testid="ladder-ribbon">
          {ladder.map(({ state, count }) => <span key={state} style={{ flex: count, background: RUNG_COLOR[state] }} data-testid={`ribbon-${state}`} />)}
        </div>
      </div>

      <div className="grid grid-cols-2 gap-2 md:grid-cols-3 xl:grid-cols-7" data-testid="integration-grid">
        {channels.map((channel, index) => (
          <div key={channel.key} className={cn('flex min-w-0 flex-col [&>*]:flex-1', index === channels.length - 1 && LAST_SPAN[channels.length % 7])}>
          <ChannelCard
            channel={channel}
            health={healthByKey.get(channel.key)}
            busy={retry.isPending || syncSheets.isPending || toggle.isPending || test.isPending}
            onAct={() => act(channel)}
            onPause={() => channel.integration_id && toggle.mutate({ uuid: channel.integration_id, active: false })}
            onFailures={() => setDrawer({ channel: channel.key })}
            onOpen={() => onConfigure(channel.key)}
          />
          </div>
        ))}
      </div>

      <FailuresDrawer
        open={drawer !== null}
        channel={drawer?.channel ?? ''}
        channels={channels}
        failures={failures}
        loading={failuresQuery.isLoading}
        error={failuresQuery.isError}
        pending={retry.isPending}
        onChannel={(channel) => setDrawer({ channel })}
        onClose={() => setDrawer(null)}
        onRetry={(ids) => retry.mutate(ids)}
      />
    </div>
  )
}

function ChannelCard({ channel, health, busy, onAct, onPause, onFailures, onOpen }: {
  channel: HubChannel
  health?: HealthRow
  busy: boolean
  onAct: () => void
  onPause: () => void
  onFailures: () => void
  onOpen: () => void
}) {
  const { t, i18n } = useTranslation()
  const Icon = ICON[channel.key] ?? Webhook
  const name = t(`health.name.${channel.key}`, { defaultValue: channel.key })
  const next = channel.next_run_at ? timeOf(channel.next_run_at, i18n.language) : null
  const last = channel.last_sync_at ?? channel.last_event_at
  const days = channel.expires_at ? Math.max(0, Math.ceil((new Date(channel.expires_at).getTime() - Date.now()) / 86_400_000)) : null
  const backoff = channel.backing_off_until ? timeOf(channel.backing_off_until, i18n.language) : null
  const tip = [
    t(`ihub.tone.${channel.tone}`), channel.error, health?.blocker ? t(`health.blocker.${health.blocker}`) : null,
    channel.status === 'awaiting_credentials' ? t('ihub.awaitingTip') : null,
  ].filter(Boolean).join(' — ')

  return (
    <div
      data-testid={`integration-tile-${channel.key}`}
      title={tip}
      className="relative flex min-w-0 flex-col gap-1.5 overflow-hidden rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2 ps-3"
    >
      <span aria-hidden className="absolute inset-y-0 start-0 w-1" style={{ background: TONE_COLOR[channel.tone] }} data-tone={channel.tone} />

      <button type="button" onClick={onOpen} className="pressable flex min-w-0 items-center gap-1.5 text-start" aria-label={name}>
        <Icon className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
        <span className="t-small min-w-0 flex-1 truncate font-semibold">{name}</span>
        <span className="size-2 shrink-0 rounded-full" style={{ background: TONE_COLOR[channel.tone] }} aria-hidden />
        <span className="sr-only" data-testid={`state-${channel.key}`}>{t(`ihub.tone.${channel.tone}`)}</span>
      </button>

      {channel.status !== null && (
        <div className="flex min-w-0 items-center gap-1.5 text-[0.8125rem]" data-testid={`status-${channel.key}`} data-status={channel.status}>
          <span className="flex min-w-0 items-center gap-1 font-medium" style={{ color: STATUS_COLOR[channel.status] }}>
            <StatusIcon status={channel.status} />
            <span className="truncate">{t(`ihub.status.${channel.status}`)}</span>
          </span>
          {days !== null && channel.status === 'expiring' && (
            <span className="ms-auto shrink-0 rounded-full bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] px-1.5 tabular-nums text-[var(--color-ink)]" title={t('ihub.expiresTip', { date: dateOf(channel.expires_at, i18n.language) })} data-testid={`expires-${channel.key}`}>
              {t('ihub.expiresIn', { n: days })}
            </span>
          )}
          {channel.status === 'backing_off' && backoff && (
            <span className="ms-auto shrink-0 tabular-nums text-[var(--color-ink-muted)]" title={t('ihub.backoffTip', { time: backoff })} data-testid={`backoff-${channel.key}`}>{backoff}</span>
          )}
        </div>
      )}

      <dl className="grid grid-cols-3 gap-1 text-center">
        <Stat icon={<ArrowDownToLine className="size-3.5" />} tip={t('ihub.stat.in')} value={channel.rows_in} />
        <Stat icon={<ArrowUpFromLine className="size-3.5" />} tip={t('ihub.stat.out')} value={channel.rows_out} />
        <button
          type="button"
          onClick={onFailures}
          disabled={channel.failed === 0}
          title={t('ihub.stat.failed')}
          data-testid={`failed-${channel.key}`}
          className={cn('pressable rounded-md py-0.5', channel.failed > 0 ? 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]' : 'text-[var(--color-ink-muted)]')}
        >
          <AlertTriangle className="mx-auto size-3.5" aria-hidden />
          <span className="block text-[0.9375rem] font-semibold tabular-nums leading-tight">{channel.failed > 0 ? formatNumber(channel.failed) : '—'}</span>
        </button>
      </dl>

      <div className="flex items-center justify-between gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]">
        <span className="flex min-w-0 items-center gap-1" title={t('ihub.stat.last')} data-testid={`last-${channel.key}`}>
          <Clock className="size-3.5 shrink-0" aria-hidden />
          <span className="truncate">{last ? formatLastSeen(last, i18n.language) : '—'}</span>
        </span>
        <span className="flex shrink-0 items-center gap-1" title={t('ihub.stat.next')} data-testid={`next-sync-${channel.key}`}>
          <CalendarClock className="size-3.5" aria-hidden />
          {next ?? '—'}
        </span>
      </div>

      <div className="mt-auto flex items-center gap-1">
        {channel.action !== 'none' ? (
          <Button
            size="sm"
            variant={channel.tone === 'error' || channel.action === 'connect' || channel.action === 'reconnect' ? 'primary' : 'outline'}
            className="min-w-0 flex-1"
            loading={busy && (channel.action === 'retry' || channel.action === 'test')}
            onClick={onAct}
            icon={channel.action === 'retry' ? <RefreshCw className="size-3.5" /> : channel.action === 'test' ? <ShieldCheck className="size-3.5" /> : channel.action === 'resume' ? <Play className="size-3.5" /> : channel.action === 'reconnect' ? <RotateCcw className="size-3.5" /> : <Link2 className="size-3.5" />}
            data-testid={`action-${channel.key}`}
          >
            <span className="truncate">{t(`ihub.action.${channel.action}`)}</span>
          </Button>
        ) : <span className="flex-1" />}
        {channel.can_pause && (
          <Button size="sm" variant="ghost" onClick={onPause} title={t('ihub.action.pause')} aria-label={t('ihub.action.pause')} data-testid={`pause-${channel.key}`}>
            <Pause className="size-3.5" />
          </Button>
        )}
      </div>
    </div>
  )
}

function StatusIcon({ status }: { status: HubStatus }) {
  const cls = 'size-3.5 shrink-0'

  if (status === 'awaiting_credentials') return <KeyRound className={cls} aria-hidden />
  if (status === 'expiring') return <TimerReset className={cls} aria-hidden />
  if (status === 'connected') return <CheckCircle2 className={cls} aria-hidden />
  if (status === 'failing' || status === 'backing_off' || status === 'reconnect') return <AlertTriangle className={cls} aria-hidden />
  return <Link2 className={cls} aria-hidden />
}

function timeOf(iso: string, language: string): string {
  return new Intl.DateTimeFormat(language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { hour: 'numeric', minute: '2-digit' }).format(new Date(iso))
}

function dateOf(iso: string | null, language: string): string {
  return iso ? new Intl.DateTimeFormat(language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(iso)) : '—'
}

function Stat({ icon, tip, value }: { icon: React.ReactNode; tip: string; value: number | null }) {
  return (
    <div className="rounded-md py-0.5 text-[var(--color-ink-muted)]" title={tip}>
      <span className="mx-auto block w-fit" aria-hidden>{icon}</span>
      <span className="block text-[0.9375rem] font-semibold tabular-nums leading-tight text-[var(--color-ink)]">{value === null ? '—' : formatNumber(value)}</span>
    </div>
  )
}

function Figure({ icon, tip, value, testId }: { icon: React.ReactNode; tip: string; value: string; testId: string }) {
  return (
    <div className="flex items-center gap-1.5" title={tip} data-testid={testId}>
      <span className="text-[var(--color-ink-muted)]" aria-hidden>{icon}</span>
      <span className="text-[1.0625rem] font-semibold tabular-nums">{value}</span>
    </div>
  )
}

function FailuresDrawer({ open, channel, channels, failures, loading, error, pending, onChannel, onClose, onRetry }: {
  open: boolean
  channel: string
  channels: HubChannel[]
  failures: HubFailure[]
  loading: boolean
  error: boolean
  pending: boolean
  onChannel: (key: string) => void
  onClose: () => void
  onRetry: (ids: string[]) => void
}) {
  const { t, i18n } = useTranslation()
  const [group, setGroup] = useState('')
  const withFailures = channels.filter((c) => failures.some((f) => f.channel === c.key))
  const visible = failures.filter((f) => (channel === '' || f.channel === channel) && (group === '' || f.group === group))
  const retryable = visible.filter((f) => f.retryable)

  return (
    <Drawer open={open} onClose={onClose} title={t('ihub.failures')} size="lg" testId="failures-drawer">
      <div className="space-y-2.5">
        <FilterChips
          label={t('ihub.channel')}
          allLabel={t('common.all')}
          value={channel}
          onChange={onChannel}
          testId="failures-channel"
          options={withFailures.map((c) => ({ key: c.key, label: t(`health.name.${c.key}`, { defaultValue: c.key }), color: TONE_COLOR[c.tone] }))}
        />
        <FilterChips
          label={t('ihub.reason')}
          allLabel={t('common.all')}
          value={group}
          onChange={setGroup}
          testId="failures-group"
          options={GROUPS.filter((g) => failures.some((f) => f.group === g)).map((g) => ({ key: g, label: t(`ihub.groups.${g}`), color: GROUP_COLOR[g] }))}
        />

        {retryable.length > 0 && (
          <Button size="sm" loading={pending} onClick={() => onRetry(retryable.map((f) => f.id))} icon={<RefreshCw className="size-3.5" />} data-testid="retry-all">
            {t('ihub.retryAll', { n: retryable.length })}
          </Button>
        )}

        {error ? <ErrorState message={t('automation.slow')} />
          : loading ? <Skeleton className="h-32" />
            : visible.length === 0 ? <EmptyState title={t('ihub.none')} />
              : (
                <ul className="space-y-1.5" data-testid="failures-list">
                  {visible.map((item) => (
                    <li key={item.id} className="flex min-w-0 items-start gap-2 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2" data-testid={`failure-${item.id}`}>
                      <span aria-hidden className="mt-1 size-2.5 shrink-0 rounded-full" style={{ background: GROUP_COLOR[item.group] }} title={t(`ihub.groups.${item.group}`)} />
                      <div className="min-w-0 flex-1">
                        <div className="flex min-w-0 items-center gap-1.5">
                          <span className="t-small truncate font-semibold">{t(`health.name.${item.channel}`, { defaultValue: item.channel })}</span>
                          <span className="t-caption shrink-0">{t(`ihub.kinds.${item.kind}`)}</span>
                          {item.count > 1 && <span className="t-caption shrink-0 tabular-nums">{t('ihub.count', { n: item.count })}</span>}
                        </div>
                        <p className="truncate text-[0.875rem] text-[var(--color-ink-muted)]" title={item.reason}>{item.reason || '—'}</p>
                        <p className="t-caption tabular-nums">{formatLastSeen(item.at, i18n.language)} · {t('ihub.attempts', { n: item.attempts })}</p>
                      </div>
                      {item.retryable ? (
                        <Button size="sm" variant="outline" loading={pending} onClick={() => onRetry([item.id])} icon={<RefreshCw className="size-3.5" />} data-testid={`retry-${item.id}`}>
                          {t('ihub.retryOne')}
                        </Button>
                      ) : (
                        <span className="t-caption shrink-0 self-center" title={t(item.kind === 'inbound' ? 'ihub.sender' : 'ihub.manual')}>
                          <Send className="size-4" aria-hidden />
                        </span>
                      )}
                    </li>
                  ))}
                </ul>
              )}
      </div>
    </Drawer>
  )
}
