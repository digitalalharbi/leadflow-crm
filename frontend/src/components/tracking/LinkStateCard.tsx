import { useState } from 'react'
import { Trophy, BarChart3, Copy, ExternalLink, FlaskConical, Pause, Pencil, Play, QrCode } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { platformColor } from '@/components/charts'
import { MiniTrend } from '@/components/charts/MiniTrend'
import { BoardCard, MetricPill } from '@/components/ui'
import { formatNumber } from '@/lib/format'
import { leadRate, linkState, STATE_TONE } from '@/lib/linkCentre'
import type { TrackingLink } from '@/features/tracking'
import { CHANNEL_ICON, CHANNEL_PLATFORM } from './channels'
import { cn } from '@/lib/cn'
import { barWidth } from '@/components/boards/boardMath'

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

/**
 * One link in the automation board's logic: what it is (head), what happened in the period (taps, leads and a drawn trend)
 * -> what to do about it, in the state's colour, and the actions at the foot. A paused or expired link is a state, not a hidden row.
 */
export function LinkStateCard({ link, spark, actions, canEdit, ahead }: { link: TrackingLink; ahead?: boolean; spark?: { clicks: number[]; leads: number[] }; actions: LinkCardActions; canEdit: boolean }) {
  const { t, i18n } = useTranslation()
  const [confirming, setConfirming] = useState(false)
  const state = linkState(link)
  const tone = STATE_TONE[state]
  const Icon = CHANNEL_ICON[link.channel]
  const color = CHANNEL_PLATFORM[link.channel] ? platformColor(CHANNEL_PLATFORM[link.channel]) : platformColor(link.channel)
  const rate = leadRate(link.stats.clicks, link.stats.leads)
  const wa = link.channel === 'whatsapp'
  const sub = [link.project?.name, link.campaign?.name].filter(Boolean).join(' · ')

  return (
    <BoardCard
      testId={`link-${link.token}`}
      title={link.name}
      icon={Icon}
      tone={tone}
      figure={formatNumber(link.stats.leads, i18n.language)}
      share={link.stats.clicks > 0 ? barWidth(link.stats.leads * 4, link.stats.clicks) : null}
      what={(
        <span className="flex min-w-0 flex-col gap-1" data-testid={`link-${link.token}-what`}>
          <span className="flex flex-wrap items-center gap-1">
            <MetricPill label={wa ? t('linkCentre.centre.waClicks') : t('tracking.stat.clicks')} value={formatNumber(link.stats.clicks, i18n.language)} />
            <MetricPill label={t('linkCentre.centre.allTime')} value={formatNumber(link.stats.leads, i18n.language)} testId={`alltime-${link.token}`} />
            {ahead && <MetricPill tone="good" icon={Trophy} label={t('linkCentre.board.ahead')} value="" testId={`ahead-${link.token}`} />}
            <MetricPill label={t('linkCentre.centre.rate')} value={rate === null ? null : `${rate < 10 ? rate.toFixed(1) : Math.round(rate)}%`} />
          </span>
          {link.link_source && (
            <span className="flex flex-wrap items-center gap-1">
              <MetricPill label={t('linkCentre.source.declared')} value={link.link_source.campaign || link.link_source.platform || ''} testId={`declared-${link.token}`} />
              {link.provider_campaign_matched && <MetricPill tone="good" label={t('linkCentre.source.matched')} value="" testId={`matched-${link.token}`} />}
            </span>
          )}
          {spark && spark.clicks.some((n) => n > 0) ? <MiniTrend values={spark.clicks} color={color} label={t('tracking.stat.clicks')} /> : <span className="t-caption">{sub || '—'}</span>}
        </span>
      )}
      decision={<span data-testid={`link-state-${link.token}`} data-state={state}><b>{t(`linkCentre.centre.state.${state}`)}</b><br />{t(`linkCentre.centre.decision.${state}`)}</span>}
      foot={(
        <>
          <button type="button" className={iconBtn} onClick={actions.onCopy} title={t('tracking.copy')} aria-label={t('tracking.copy')} data-testid={`copy-link-${link.token}`}><Copy className="size-4" aria-hidden /></button>
          <button type="button" className={iconBtn} onClick={actions.onQr} title={t('tracking.qr.title')} aria-label={t('tracking.qr.title')} data-testid={`qr-link-${link.token}`}><QrCode className="size-4" aria-hidden /></button>
          <button type="button" className={iconBtn} onClick={actions.onTest} title={t('linkCentre.test.open')} aria-label={t('linkCentre.test.open')} data-testid={`test-link-${link.token}`}><FlaskConical className="size-4" aria-hidden /></button>
          {link.landing_url && <a href={link.landing_url} target="_blank" rel="noreferrer noopener" className={iconBtn} title={t('linkCentre.centre.preview')} aria-label={t('linkCentre.centre.preview')} data-testid={`preview-link-${link.token}`}><ExternalLink className="size-4" aria-hidden /></a>}
          <button type="button" className={iconBtn} onClick={actions.onAnalytics} title={t('hub.analytics.title')} aria-label={t('hub.analytics.title')} data-testid={`analytics-link-${link.token}`}><BarChart3 className="size-4" aria-hidden /></button>
          {canEdit && (
            <>
              <button type="button" className={iconBtn} onClick={actions.onEdit} title={t('linkCentre.centre.edit')} aria-label={t('linkCentre.centre.edit')} data-testid={`open-link-${link.token}`}><Pencil className="size-4" aria-hidden /></button>
              {confirming ? (
                <span className="ms-auto inline-flex items-center gap-1" data-testid={`confirm-${link.token}`}>
                  <button type="button" onClick={() => { setConfirming(false); actions.onToggle() }} className="pressable rounded-full bg-[var(--color-danger)] px-2.5 py-1 text-[0.8125rem] font-bold text-white" data-testid={`confirm-toggle-${link.token}`}>{t(link.is_active ? 'linkCentre.centre.confirmPause' : 'linkCentre.centre.confirmResume')}</button>
                  <button type="button" onClick={() => setConfirming(false)} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem]">{t('common.cancel')}</button>
                </span>
              ) : (
                <button type="button" className={cn(iconBtn, 'ms-auto')} onClick={() => setConfirming(true)} title={t(link.is_active ? 'linkCentre.centre.pause' : 'linkCentre.centre.resume')} aria-label={t(link.is_active ? 'linkCentre.centre.pause' : 'linkCentre.centre.resume')} data-testid={`toggle-link-${link.token}`}>
                  {link.is_active ? <Pause className="size-4" aria-hidden /> : <Play className="size-4" aria-hidden />}
                </button>
              )}
            </>
          )}
        </>
      )}
    />
  )
}
