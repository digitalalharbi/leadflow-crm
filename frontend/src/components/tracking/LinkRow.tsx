import { useState } from 'react'
import { Trophy, BarChart3, Copy, ExternalLink, FlaskConical, Pause, Pencil, Play, QrCode } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { platformColor } from '@/components/charts'
import { MiniTrend } from '@/components/charts/MiniTrend'
import { MetricPill } from '@/components/ui'
import { formatNumber } from '@/lib/format'
import { leadRate, linkState, STATE_TONE } from '@/lib/linkCentre'
import type { TrackingLink } from '@/features/tracking'
import { CHANNEL_ICON, CHANNEL_PLATFORM } from './channels'
import { cn } from '@/lib/cn'

export interface LinkCardActions {
  onCopy: () => void
  onQr: () => void
  onAnalytics: () => void
  onEdit: () => void
  onTest: () => void
  /** Pause or resume. Always asked twice: a live billboard code must not go dark by a stray tap. */
  onToggle: () => void
}

const iconBtn = 'pressable grid size-8 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]'

/** What a toggle shows while asking twice. */
const TONE_DOT: Record<string, string> = { good: 'bg-[var(--color-success)]', warn: 'bg-[var(--color-warning)]', bad: 'bg-[var(--color-danger)]', neutral: 'bg-[var(--color-ink-muted)]', brand: 'bg-[var(--color-brand)]' }

/**
 * One link as ONE dense row: state dot, channel mark, name with its project, taps, leads, rate and a drawn trend, then the
 * actions. Nothing is clipped by a fixed height and nothing scrolls sideways: the row wraps on a phone. The decision the state
 * asks for is the row's tooltip and its state word, never a second box. Pause and resume are asked twice.
 */
export function LinkRow({ link, spark, actions, canEdit, ahead }: { link: TrackingLink; ahead?: boolean; spark?: { clicks: number[]; leads: number[] }; actions: LinkCardActions; canEdit: boolean }) {
  const { t, i18n } = useTranslation()
  const [confirming, setConfirming] = useState(false)
  const state = linkState(link)
  const tone = STATE_TONE[state]
  const Icon = CHANNEL_ICON[link.channel]
  const color = CHANNEL_PLATFORM[link.channel] ? platformColor(CHANNEL_PLATFORM[link.channel]) : platformColor(link.channel)
  const rate = leadRate(link.stats.clicks, link.stats.leads)
  const wa = link.channel === 'whatsapp'
  const sub = [link.project?.name, link.campaign?.name].filter(Boolean).join(' · ')
  const decision = `${t(`linkCentre.centre.state.${state}`)} — ${t(`linkCentre.centre.decision.${state}`)}`

  return (
    <div data-testid={`link-${link.token}`} className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-[var(--color-line)] px-2 py-2 last:border-b-0" title={decision}>
      <span className={cn('size-2.5 shrink-0 rounded-full', TONE_DOT[tone] ?? TONE_DOT.neutral)} aria-hidden />
      {Icon && <Icon className="size-4 shrink-0" style={{ color }} aria-hidden />}
      <span className="min-w-[8rem] flex-1 basis-40">
        <span className="block truncate text-sm font-semibold" title={link.name}>{link.name}</span>
        <span className="flex min-w-0 items-center gap-1.5">
          <span className="truncate t-caption" title={sub}>{sub || '—'}</span>
          <span data-testid={`link-state-${link.token}`} data-state={state} className="shrink-0 text-[0.75rem] font-bold">{t(`linkCentre.centre.state.${state}`)}</span>
        </span>
      </span>
      <span className="flex shrink-0 flex-wrap items-center gap-1" data-testid={`link-${link.token}-what`}>
        <MetricPill label={wa ? t('linkCentre.centre.waClicks') : t('tracking.stat.clicks')} value={formatNumber(link.stats.clicks, i18n.language)} />
        <MetricPill label={t('tracking.stat.leads')} value={formatNumber(link.stats.leads, i18n.language)} />
        <MetricPill label={t('linkCentre.centre.rate')} value={rate === null ? null : `${rate < 10 ? rate.toFixed(1) : Math.round(rate)}%`} />
        <MetricPill label={t('linkCentre.centre.allTime')} value="" testId={`alltime-${link.token}`} />
        {link.link_source && <MetricPill label={t('linkCentre.source.declared')} value={link.link_source.campaign || link.link_source.platform || ''} testId={`declared-${link.token}`} />}
        {link.link_source && link.provider_campaign_matched && <MetricPill tone="good" label={t('linkCentre.source.matched')} value="" testId={`matched-${link.token}`} />}
        {ahead && <MetricPill tone="good" icon={Trophy} label={t('linkCentre.board.ahead')} value="" testId={`ahead-${link.token}`} />}
      </span>
      {spark && spark.clicks.some((n) => n > 0) && <span className="hidden w-20 shrink-0 sm:block"><MiniTrend values={spark.clicks} color={color} label={t('tracking.stat.clicks')} /></span>}
      <span className="ms-auto flex shrink-0 items-center gap-1">
        <button type="button" className={iconBtn} onClick={actions.onAnalytics} title={t('hub.analytics.title')} aria-label={t('hub.analytics.title')} data-testid={`analytics-link-${link.token}`}><BarChart3 className="size-4" aria-hidden /></button>
        <button type="button" className={iconBtn} onClick={actions.onCopy} title={t('tracking.copy')} aria-label={t('tracking.copy')} data-testid={`copy-link-${link.token}`}><Copy className="size-4" aria-hidden /></button>
        <button type="button" className={iconBtn} onClick={actions.onQr} title={t('tracking.qr.title')} aria-label={t('tracking.qr.title')} data-testid={`qr-link-${link.token}`}><QrCode className="size-4" aria-hidden /></button>
        <button type="button" className={iconBtn} onClick={actions.onTest} title={t('linkCentre.test.open')} aria-label={t('linkCentre.test.open')} data-testid={`test-link-${link.token}`}><FlaskConical className="size-4" aria-hidden /></button>
        {link.landing_url && <a href={link.landing_url} target="_blank" rel="noreferrer noopener" className={iconBtn} title={t('linkCentre.centre.preview')} aria-label={t('linkCentre.centre.preview')} data-testid={`preview-link-${link.token}`}><ExternalLink className="size-4" aria-hidden /></a>}
        {canEdit && (
          <>
            <button type="button" className={iconBtn} onClick={actions.onEdit} title={t('linkCentre.centre.edit')} aria-label={t('linkCentre.centre.edit')} data-testid={`open-link-${link.token}`}><Pencil className="size-4" aria-hidden /></button>
            {confirming ? (
              <span className="inline-flex items-center gap-1" data-testid={`confirm-${link.token}`}>
                <button type="button" onClick={() => { setConfirming(false); actions.onToggle() }} className="pressable rounded-full bg-[var(--color-danger)] px-2.5 py-1 text-[0.8125rem] font-bold text-white" data-testid={`confirm-toggle-${link.token}`}>{t(link.is_active ? 'linkCentre.centre.confirmPause' : 'linkCentre.centre.confirmResume')}</button>
                <button type="button" onClick={() => setConfirming(false)} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem]">{t('common.cancel')}</button>
              </span>
            ) : (
              <button type="button" className={iconBtn} onClick={() => setConfirming(true)} title={t(link.is_active ? 'linkCentre.centre.pause' : 'linkCentre.centre.resume')} aria-label={t(link.is_active ? 'linkCentre.centre.pause' : 'linkCentre.centre.resume')} data-testid={`toggle-link-${link.token}`}>
                {link.is_active ? <Pause className="size-4" aria-hidden /> : <Play className="size-4" aria-hidden />}
              </button>
            )}
          </>
        )}
      </span>
    </div>
  )
}
