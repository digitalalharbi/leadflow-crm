import { useMemo, useState } from 'react'
import { AlertTriangle, ArrowDownToLine, CalendarClock, CheckCircle2, Clock, Hourglass, KeyRound, Link2, Pause, Play, RefreshCw, RotateCcw, Settings2, ShieldCheck, Unplug, ClipboardList, History, Send, Users } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { StateFlowCard, StateRibbon } from '@/components/status'
import { Button } from '@/components/ui'
import { PlatformChips } from '@/components/ui/PlatformChips'
import type { ConnState } from '@/features/connState'
import { AD_KEYS, CHANNEL_GROUPS, capabilitiesOf, type Capability, OWNER_ONLY, channelState, dominantCategory, failuresOf, groupOf, isReceiving, reasonOf, CATEGORY_FIX } from '@/features/integrationCommand'
import type { HubChannel, HubFailure } from '@/features/integrationHub'
import { formatLastSeen, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

const CAP_ICON: Record<Capability, LucideIcon> = { oauth: ShieldCheck, forms: ClipboardList, pull: ArrowDownToLine, push: Send, history: History }

/**
 * One card per channel, drawn like the automation board: the channel's mark and state, what happened (one short line with its number),
 * what is needed (in the state's colour) and the one action at the foot. The detail is in a drawer; nothing here is a form.
 * "Connected" is never enough: a connected channel with nothing received says so.
 */
export function ChannelBoard({ channels, failures, manage, onAct, onConnect, onOpen, onFailures, onPause, busy, state, onState }: {
  channels: HubChannel[]
  failures: HubFailure[]
  /** Whether this person may configure channels; without it the cards are read-only and show no configuration. */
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
  const [platform, setPlatform] = useState('')
  const states = useMemo(() => channels.map(channelState), [channels])
  const shown = useMemo(() => channels.filter((c) => (state === '' || channelState(c) === state) && (group === '' || groupOf(c.key) === group) && (platform === '' || c.key === platform)), [channels, state, group, platform])
  const groups = (Object.keys(CHANNEL_GROUPS) as Array<keyof typeof CHANNEL_GROUPS>).filter((g) => channels.some((c) => groupOf(c.key) === g))

  return (
    <section className="space-y-2" aria-label={t('icmd.channels')} data-testid="channel-board">
      <StateRibbon states={states} value={state} onChange={onState} testId="channel-ribbon" />
      <div className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-1">
        <div role="group" aria-label={t('icmd.groupLabel')} className="flex flex-wrap items-center gap-1" data-testid="channel-groups">
          {groups.map((g) => (
            <button key={g} type="button" aria-pressed={group === g} onClick={() => setGroup(group === g ? '' : g)}
              className={cn('pressable rounded-full px-3 py-1 text-[0.875rem] font-semibold', group === g ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
              {t(`icmd.group.${g}`)}
            </button>
          ))}
        </div>
        <PlatformChips label={t('icmd.channel')} allLabel={t('common.all')} value={platform} onChange={setPlatform} testId="channel-platform"
          platforms={channels.filter((c) => AD_KEYS.includes(c.key)).map((c) => c.key)} names={Object.fromEntries(channels.map((c) => [c.key, t(`health.name.${c.key}`, { defaultValue: c.key })]))} />
      </div>

      <ul className="grid auto-rows-fr gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(19rem,100%),1fr))]" data-testid="channel-cards">
        {shown.map((channel) => (
          <ChannelCard key={channel.key} channel={channel} failures={failuresOf(failures, channel.key)} manage={manage} busy={busy}
            onAct={() => onAct(channel)} onConnect={() => onConnect(channel)} onOpen={() => onOpen(channel)} onFailures={() => onFailures(channel)} onPause={() => onPause(channel)} />
        ))}
      </ul>
      {shown.length === 0 && <p className="t-caption py-6 text-center" data-testid="channels-none">{t('icmd.noneInFilter')}</p>}
    </section>
  )
}

function ChannelCard({ channel, failures, manage, busy, onAct, onConnect, onOpen, onFailures, onPause }: {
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
  const awaitingApp = channel.status === 'awaiting_credentials' && channel.oauth_available === false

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

    return {
      label: t(`ihub.action.${channel.action}`),
      icon: channel.action === 'retry' ? RefreshCw : channel.action === 'test' ? ShieldCheck : Play,
      run: onAct,
      solid: state === 'error',
    }
  })()

  return (
    <StateFlowCard
      testId={`integration-tile-${channel.key}`}
      state={state}
      mark={<ProviderMark provider={channel.key} />}
      title={name}
      subtitle={t(`icmd.group.${groupOf(channel.key) === 'other' ? 'sources' : groupOf(channel.key)}`)}
      happened={happened}
      required={required}
      onOpen={allowed ? onOpen : undefined}
      foot={
        <>
          {allowed && (
            <span className="flex items-center gap-1 text-[var(--color-ink-muted)]" data-testid={`caps-${channel.key}`}>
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
          {awaitingApp && (
            <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" title={t('ihub.awaitingTip')} data-testid={`awaiting-${channel.key}`}>
              <Hourglass className="size-3.5" aria-hidden />{t('icmd.awaitingReady')}
            </span>
          )}
          {primary && (
            <Button size="sm" variant={primary.solid ? 'primary' : 'outline'} icon={<primary.icon className="size-3.5" />} loading={busy && (channel.action === 'retry' || channel.action === 'test')} onClick={primary.run} data-testid={`action-${channel.key}`}>
              {primary.label}
            </Button>
          )}
          {channel.failed > 0 && allowed && (
            <Button size="sm" variant="ghost" icon={<AlertTriangle className="size-3.5 text-[var(--color-danger)]" />} onClick={onFailures} data-testid={`failed-${channel.key}`}>
              <span className="tabular-nums">{formatNumber(channel.failed, i18n.language)}</span>
            </Button>
          )}
          {channel.can_pause && allowed && (
            <Button size="sm" variant="ghost" onClick={onPause} title={t('ihub.action.pause')} aria-label={t('ihub.action.pause')} data-testid={`pause-${channel.key}`} icon={<Pause className="size-3.5" />} />
          )}
          {allowed && (
            <Button size="sm" variant="ghost" onClick={onOpen} title={t('icmd.details')} aria-label={t('icmd.details')} data-testid={`open-${channel.key}`} icon={<Unplug className="size-3.5 rotate-90" />} />
          )}
          <span className="ms-auto flex min-w-0 items-center gap-2 text-[0.8125rem] font-normal text-[var(--color-ink-muted)]">
            <span className="flex min-w-0 items-center gap-1" title={t('ihub.stat.last')} data-testid={`last-${channel.key}`}>
              <Clock className="size-3.5 shrink-0" aria-hidden /><span className="truncate">{allowed && last ? formatLastSeen(last, i18n.language) : '—'}</span>
            </span>
            <span className="hidden items-center gap-1 sm:flex" title={t('ihub.stat.next')} data-testid={`next-sync-${channel.key}`}>
              <CalendarClock className="size-3.5" aria-hidden />
              {allowed && channel.next_run_at ? new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { hour: 'numeric', minute: '2-digit' }).format(new Date(channel.next_run_at)) : '—'}
            </span>
          </span>
        </>
      }
    />
  )
}

