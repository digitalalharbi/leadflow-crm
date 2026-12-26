import { useMemo, useState } from 'react'
import { AlertTriangle, ArrowDownToLine, CheckCircle2, Hourglass, KeyRound, Link2, Pause, Play, RefreshCw, RotateCcw, Settings2, ShieldCheck, ChevronLeft, ClipboardList, History, Send, Users, X } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { CompactList, CompactRow, DetailSheet, StatusStrip } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import type { ConnState } from '@/features/connState'
import { CHANNEL_GROUPS, capabilitiesOf, type Capability, OWNER_ONLY, channelState, dominantCategory, failuresOf, groupOf, isReceiving, reasonOf, CATEGORY_FIX } from '@/features/integrationCommand'
import type { HubChannel, HubFailure } from '@/features/integrationHub'
import { formatLastSeen, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

const CAP_ICON: Record<Capability, LucideIcon> = { oauth: ShieldCheck, forms: ClipboardList, pull: ArrowDownToLine, push: Send, history: History }
const TONE: Record<ConnState, Tone> = { connected: 'good', error: 'bad', reconnect: 'warn', awaiting_credentials: 'warn', awaiting_provider_approval: 'warn', idle: 'neutral', paused: 'neutral' }
/** Problems first, then what is really connected, then what is not linked yet. */
const RANK: Record<ConnState, number> = { error: 0, reconnect: 0, connected: 1, awaiting_credentials: 2, awaiting_provider_approval: 2, idle: 3, paused: 3 }
const iconBtn = 'pressable inline-grid size-8 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]'

/** A channel waiting for the platform's own app keys, which only the owner can enter: said once for all of them, never per channel. */
const isWaitingOwner = (c: HubChannel) => c.status === 'awaiting_credentials' && c.oauth_available === false

/**
 * The channels as one compact list: what needs a person first, then what really receives, then what is not linked yet. The channels
 * that all wait for the same thing (the owner's platform keys) are ONE strip with a count, and their names open in a drawer.
 * A row is one line: state mark, name, what happened or what is needed, one figure, one action. Nothing here is a form.
 */
export function ChannelBoard({ channels, failures, manage, onAct, onConnect, onOpen, onFailures, onPause, busy, state, onState }: {
  channels: HubChannel[]
  failures: HubFailure[]
  /** Whether this person may configure channels; without it the rows are read-only and show no configuration. */
  manage: boolean
  onAct: (channel: HubChannel) => void
  onConnect: (channel: HubChannel) => void
  onOpen: (channel: HubChannel) => void
  onFailures: (channel: HubChannel) => void
  onPause: (channel: HubChannel) => void
  busy: boolean
  state: ConnState | ''
  onState: (state: ConnState | '') => void
}) {
  const { t } = useTranslation()
  const [group, setGroup] = useState('')
  const [sheet, setSheet] = useState(false)
  const matches = (c: HubChannel) => (state === '' || channelState(c) === state) && (group === '' || groupOf(c.key) === group)
  const waiting = useMemo(() => channels.filter((c) => isWaitingOwner(c) && matches(c)), [channels, state, group])
  const shown = useMemo(
    () => channels.filter((c) => !isWaitingOwner(c) && matches(c)).toSorted((a, b) => RANK[channelState(a)] - RANK[channelState(b)] || b.failed - a.failed),
    [channels, state, group],
  )
  const groups = (Object.keys(CHANNEL_GROUPS) as Array<keyof typeof CHANNEL_GROUPS>).filter((g) => channels.some((c) => groupOf(c.key) === g))
  const name = (c: HubChannel) => t(`health.name.${c.key}`, { defaultValue: c.key })

  return (
    <section className="space-y-2" aria-label={t('icmd.channels')} data-testid="channel-board">
      <div className="flex min-w-0 flex-wrap items-center gap-1" data-testid="channel-groups" role="group" aria-label={t('icmd.groupLabel')}>
        {groups.map((g) => (
          <button key={g} type="button" aria-pressed={group === g} onClick={() => setGroup(group === g ? '' : g)}
            className={cn('pressable rounded-full px-3 py-1 text-[0.875rem] font-semibold', group === g ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
            {t(`icmd.group.${g}`)}
          </button>
        ))}
        {state !== '' && (
          <button type="button" onClick={() => onState('')} className="pressable inline-flex items-center gap-1 rounded-full bg-[var(--brand-soft)] px-3 py-1 text-[0.875rem] font-semibold" data-testid="channel-state-clear">
            {t(`connState.${state}`, { defaultValue: state })}<X className="size-3.5" aria-hidden />
          </button>
        )}
      </div>

      {waiting.length > 0 && (
        <StatusStrip tone="warn" icon={Hourglass} label={t('icmd.waiting.label')} count={waiting.length} detail={waiting.map(name).join(' · ')} onOpen={() => setSheet(true)} testId="waiting-owner" />
      )}

      <CompactList testId="channel-cards" label={t('icmd.channels')}>
        {shown.map((channel) => (
          <ChannelRow key={channel.key} channel={channel} failures={failuresOf(failures, channel.key)} manage={manage} busy={busy}
            onAct={() => onAct(channel)} onConnect={() => onConnect(channel)} onOpen={() => onOpen(channel)} onFailures={() => onFailures(channel)} onPause={() => onPause(channel)} />
        ))}
      </CompactList>
      {shown.length === 0 && waiting.length === 0 && <p className="t-caption py-6 text-center" data-testid="channels-none">{t('icmd.noneInFilter')}</p>}

      <DetailSheet open={sheet} onClose={() => setSheet(false)} title={t('icmd.waiting.label')} subtitle={t('icmd.waiting.hint')} testId="waiting-owner-sheet">
        <CompactList>
          {waiting.map((c) => (
            <CompactRow key={c.key} testId={`awaiting-${c.key}`} title={name(c)} subtitle={t(`icmd.group.${groupOf(c.key) === 'other' ? 'sources' : groupOf(c.key)}`)} tone="warn" mark={t('icmd.awaitingReady')} icon={Hourglass}
              action={<button type="button" onClick={() => { setSheet(false); onOpen(c) }} aria-label={name(c)} title={name(c)} className="pressable grid size-8 place-items-center rounded-full bg-[var(--color-chrome-fill)]" data-testid={`open-${c.key}`}><ChevronLeft className="size-4 ltr:rotate-180" aria-hidden /></button>}>
              <ProviderMark provider={c.key} />
            </CompactRow>
          ))}
        </CompactList>
      </DetailSheet>
    </section>
  )
}

function ChannelRow({ channel, failures, manage, busy, onAct, onConnect, onOpen, onFailures, onPause }: {
  channel: HubChannel; failures: HubFailure[]; manage: boolean; busy: boolean
  onAct: () => void; onConnect: () => void; onOpen: () => void; onFailures: () => void; onPause: () => void
}) {
  const { t, i18n } = useTranslation()
  const state = channelState(channel)
  const owner = (OWNER_ONLY as readonly string[]).includes(channel.key)
  // A channel whose settings are the owner's: a person without the right sees its state, never its numbers, mailboxes or keys.
  const allowed = manage || !owner
  const category = dominantCategory(failures, channel.error)
  const receiving = isReceiving(channel)
  const last = channel.last_sync_at ?? channel.last_event_at
  const name = t(`health.name.${channel.key}`, { defaultValue: channel.key })
  const awaitingApp = isWaitingOwner(channel)

  const happened = (() => {
    if (state === 'error' || channel.failed > 0) {
      return { icon: AlertTriangle as LucideIcon, text: category ? t(`icmd.cat.${category}`) : t('icmd.happened.error'), value: channel.failed > 0 ? formatNumber(channel.failed, i18n.language) : undefined }
    }
    if (state === 'connected') {
      return receiving
        ? { icon: ArrowDownToLine as LucideIcon, text: t('icmd.happened.receiving'), value: formatNumber(channel.rows_in ?? 0, i18n.language) }
        : { icon: CheckCircle2 as LucideIcon, text: t('icmd.happened.quiet') }
    }

    return { text: t(`icmd.happened.${state}`) }
  })()

  const required = (() => {
    if (!allowed) return { text: t('icmd.need.ownerOnly'), icon: KeyRound as LucideIcon }
    const why = reasonOf(channel)
    if (why && !(state === 'error' && channel.failed > 0)) {
      const when = why.at ? new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(new Date(why.at)) : ''

      return { text: t(`icmd.why.${why.key}`, { when, scopes: why.detail ?? '' }), icon: (why.key === 'appMissing' ? Hourglass : why.key === 'scopes' ? KeyRound : Link2) as LucideIcon }
    }
    if (state === 'error' || channel.failed > 0) return { text: t(`icmd.fix.${category ? CATEGORY_FIX[category] : 'open'}`), icon: Settings2 as LucideIcon }
    if (state === 'connected') return receiving ? undefined : { text: t('icmd.need.firstLead'), icon: Hourglass as LucideIcon }

    return { text: t(`icmd.need.${state}`), icon: (state === 'awaiting_credentials' || state === 'awaiting_provider_approval' ? Hourglass : Link2) as LucideIcon }
  })()

  const primary = (() => {
    if (!allowed || awaitingApp) return null
    if (channel.action === 'connect' || channel.action === 'reconnect') return { label: t(`ihub.action.${channel.action}`), icon: channel.action === 'reconnect' ? RotateCcw : Link2, run: onConnect, solid: true }
    if (channel.action === 'none') return null
    // A source we only listen to cannot be retried here: the one action is to open what was turned away, and why.
    if (channel.action === 'review') return { label: t('ihub.action.review'), icon: AlertTriangle as LucideIcon, run: onFailures, solid: true }

    return {
      label: t(`ihub.action.${channel.action}`),
      icon: channel.action === 'retry' ? RefreshCw : channel.action === 'test' ? ShieldCheck : Play,
      run: onAct,
      solid: state === 'error',
    }
  })()

  const line = !allowed ? t('icmd.need.ownerOnly') : (required?.text ?? happened.text)
  const figure = channel.failed > 0 ? formatNumber(channel.failed, i18n.language) : channel.rows_in === null || !allowed ? '' : formatNumber(channel.rows_in, i18n.language)

  return (
    <CompactRow
      testId={`integration-tile-${channel.key}`}
      tone={TONE[state]}
      mark={t(`connState.${state}`, { defaultValue: state })}
      title={name}
      subtitle={line}
      onOpen={allowed ? onOpen : undefined}
      figure={figure}
      action={
        <span className="flex items-center gap-1">
          {primary && (
            <button type="button" onClick={primary.run} disabled={busy && (channel.action === 'retry' || channel.action === 'test')} title={primary.label} aria-label={primary.label} data-testid={`action-${channel.key}`}
              className={cn('pressable inline-flex h-8 items-center gap-1 rounded-full px-2.5 text-[0.8125rem] font-semibold', primary.solid ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)]')}>
              <primary.icon className="size-3.5" aria-hidden /><span className="hidden sm:inline">{primary.label}</span>
            </button>
          )}
          {channel.failed > 0 && allowed && channel.action !== 'review' && (
            <button type="button" onClick={onFailures} className={iconBtn} title={t('icmd.header.attention')} aria-label={t('icmd.header.attention')} data-testid={`failed-${channel.key}`}><AlertTriangle className="size-4 text-[var(--color-danger)]" aria-hidden /></button>
          )}
          {channel.can_pause && allowed && (
            <button type="button" onClick={onPause} className={iconBtn} title={t('ihub.action.pause')} aria-label={t('ihub.action.pause')} data-testid={`pause-${channel.key}`}><Pause className="size-4" aria-hidden /></button>
          )}
          {allowed && (
            <button type="button" onClick={onOpen} className={iconBtn} title={t('icmd.details')} aria-label={t('icmd.details')} data-testid={`open-${channel.key}`}><ChevronLeft className="size-4 rtl:rotate-0 ltr:rotate-180" aria-hidden /></button>
          )}
        </span>
      }
    >
      <ProviderMark provider={channel.key} />
      {allowed && (
        <span className="hidden items-center gap-1 text-[var(--color-ink-muted)] sm:flex" data-testid={`caps-${channel.key}`}>
          {capabilitiesOf(channel.key).map((c) => {
            const Icon = CAP_ICON[c]

            return <span key={c} title={t(`icmd.cap.${c}`)} aria-label={t(`icmd.cap.${c}`)} data-cap={c}><Icon className="size-3.5" aria-hidden /></span>
          })}
          {typeof channel.linked_accounts === 'number' && (
            <span className="inline-flex items-center gap-0.5 rounded-full bg-[var(--color-chrome-fill)] px-1.5 text-[0.75rem] font-semibold tabular-nums" title={t('icmd.accounts')} data-testid={`accounts-${channel.key}`}>
              <Users className="size-3" aria-hidden />{formatNumber(channel.linked_accounts, i18n.language)}
            </span>
          )}
        </span>
      )}
      <span className="hidden shrink-0 text-[0.8125rem] text-[var(--color-ink-muted)] md:block" title={t('ihub.stat.last')} data-testid={`last-${channel.key}`}>{allowed && last ? formatLastSeen(last, i18n.language) : '—'}</span>
    </CompactRow>
  )
}
