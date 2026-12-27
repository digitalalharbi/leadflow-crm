import { useState } from 'react'
import { Trophy, BarChart3, Copy, ExternalLink, FlaskConical, Pause, Pencil, Play, QrCode } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { platformColor } from '@/components/charts'
import { MiniTrend } from '@/components/charts/MiniTrend'
import { CompactRow, DetailSheet, MetricPill } from '@/components/ui'
import { formatNumber } from '@/lib/format'
import { leadRate, linkState, STATE_TONE } from '@/lib/linkCentre'
import type { TrackingLink } from '@/features/tracking'
import { AdUrlTemplates } from './AdUrlTemplates'
import { CHANNEL_ICON, CHANNEL_PLATFORM } from './channels'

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
 * One link as a `CompactRow` (the shared compact system): state mark, name with its project, taps, leads and rate, a drawn
 * trend, and the actions. Pressing the row opens its source detail in a `DetailSheet`: the period, where each figure comes
 * from and what it means, so a figure is never a bare number. Pause and resume are asked twice.
 */
export function LinkRow({ link, spark, actions, canEdit, ahead, days }: { link: TrackingLink; ahead?: boolean; days?: number; spark?: { clicks: number[]; leads: number[] }; actions: LinkCardActions; canEdit: boolean }) {
  const { t, i18n } = useTranslation()
  const [confirming, setConfirming] = useState(false)
  const [open, setOpen] = useState(false)
  const state = linkState(link)
  const Icon = CHANNEL_ICON[link.channel]
  const color = CHANNEL_PLATFORM[link.channel] ? platformColor(CHANNEL_PLATFORM[link.channel]) : platformColor(link.channel)
  const rate = leadRate(link.stats.clicks, link.stats.leads)
  const wa = link.channel === 'whatsapp'
  const sub = [link.project?.name, link.campaign?.name].filter(Boolean).join(' · ')
  const decision = `${t(`linkCentre.centre.state.${state}`)} — ${t(`linkCentre.centre.decision.${state}`)}`
  const n = (v: number) => formatNumber(v, i18n.language)
  const rateText = rate === null ? '—' : `${rate < 10 ? rate.toFixed(1) : Math.round(rate)}%`

  return (
    <>
      <CompactRow
        testId={`link-${link.token}`}
        title={link.name}
        subtitle={sub || decision}
        figure={n(link.stats.leads)}
        tone={STATE_TONE[state]}
        mark={decision}
        icon={Icon}
        onOpen={() => setOpen(true)}
        action={(
          <span className="flex shrink-0 items-center gap-1">
            <button type="button" className={iconBtn} onClick={actions.onAnalytics} title={t('hub.analytics.title')} aria-label={t('hub.analytics.title')} data-testid={`analytics-link-${link.token}`}><BarChart3 className="size-4" aria-hidden /></button>
            <span className="flex items-center gap-1 max-sm:hidden">
            <button type="button" className={iconBtn} onClick={actions.onCopy} title={t('tracking.copy')} aria-label={t('tracking.copy')} data-testid={`copy-link-${link.token}`}><Copy className="size-4" aria-hidden /></button>
            <button type="button" className={iconBtn} onClick={actions.onQr} title={t('tracking.qr.title')} aria-label={t('tracking.qr.title')} data-testid={`qr-link-${link.token}`}><QrCode className="size-4" aria-hidden /></button>
            <button type="button" className={iconBtn} onClick={actions.onTest} title={t('linkCentre.test.open')} aria-label={t('linkCentre.test.open')} data-testid={`test-link-${link.token}`}><FlaskConical className="size-4" aria-hidden /></button>
            {link.landing_url && <a href={link.landing_url} target="_blank" rel="noreferrer noopener" className={iconBtn} title={t('linkCentre.centre.preview')} aria-label={t('linkCentre.centre.preview')} data-testid={`preview-link-${link.token}`}><ExternalLink className="size-4" aria-hidden /></a>}
            </span>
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
        )}
      >
        <span className="flex min-w-0 shrink items-center gap-1 max-sm:hidden" data-testid={`link-${link.token}-what`}>
          <span data-testid={`link-state-${link.token}`} data-state={state} className="sr-only">{t(`linkCentre.centre.state.${state}`)}</span>
          <MetricPill label={wa ? t('linkCentre.centre.waClicks') : t('tracking.stat.clicks')} value={n(link.stats.clicks)} />
          <MetricPill label={t('linkCentre.centre.rate')} value={rate === null ? null : rateText} />
          <MetricPill label={t('linkCentre.centre.allTime')} value="" testId={`alltime-${link.token}`} />
          {link.link_source && <MetricPill label={t('linkCentre.source.declared')} value={link.link_source.campaign || link.link_source.platform || ''} testId={`declared-${link.token}`} />}
          {link.link_source && link.provider_campaign_matched && <MetricPill tone="good" label={t('linkCentre.source.matched')} value="" testId={`matched-${link.token}`} />}
          {ahead && <MetricPill tone="good" icon={Trophy} label={t('linkCentre.board.ahead')} value="" testId={`ahead-${link.token}`} />}
          {spark && spark.clicks.some((v) => v > 0) && <span className="hidden w-16 shrink-0 md:block"><MiniTrend values={spark.clicks} color={color} label={t('tracking.stat.clicks')} /></span>}
        </span>
      </CompactRow>
      <DetailSheet open={open} onClose={() => setOpen(false)} title={link.name} subtitle={sub || undefined} testId={`link-detail-${link.token}`}
        actions={<button type="button" className="pressable rounded-full bg-[var(--color-chrome-fill)] px-3 py-1.5 text-sm font-semibold" onClick={() => { setOpen(false); actions.onAnalytics() }}>{t('hub.analytics.title')}</button>}>
        <div className="mb-3 flex flex-wrap items-center gap-1 sm:hidden" data-testid={`link-detail-actions-${link.token}`}>
          <button type="button" className={iconBtn} onClick={actions.onCopy} title={t('tracking.copy')} aria-label={t('tracking.copy')}><Copy className="size-4" aria-hidden /></button>
          <button type="button" className={iconBtn} onClick={actions.onQr} title={t('tracking.qr.title')} aria-label={t('tracking.qr.title')} data-testid={`sheet-qr-${link.token}`}><QrCode className="size-4" aria-hidden /></button>
          <button type="button" className={iconBtn} onClick={actions.onTest} title={t('linkCentre.test.open')} aria-label={t('linkCentre.test.open')}><FlaskConical className="size-4" aria-hidden /></button>
          {link.landing_url && <a href={link.landing_url} target="_blank" rel="noreferrer noopener" className={iconBtn} title={t('linkCentre.centre.preview')} aria-label={t('linkCentre.centre.preview')}><ExternalLink className="size-4" aria-hidden /></a>}
        </div>
        <dl className="space-y-3 text-sm" data-testid={`link-detail-body-${link.token}`}>
          <div><dt className="t-caption">{t('linkCentre.centre.detail.state')}</dt><dd className="font-semibold">{decision}</dd></div>
          <div><dt className="t-caption">{t('linkCentre.centre.detail.period')}</dt><dd>{t('linkCentre.centre.detail.periodValue', { days: days ?? 30 })}</dd></div>
          <div><dt className="t-caption">{wa ? t('linkCentre.centre.waClicks') : t('tracking.stat.clicks')}</dt><dd><b dir="ltr">{n(link.stats.clicks)}</b> — {t(wa ? 'linkCentre.centre.detail.waDef' : 'linkCentre.centre.detail.clicksDef')}</dd></div>
          <div><dt className="t-caption">{t('tracking.stat.leads')}</dt><dd><b dir="ltr">{n(link.stats.leads)}</b> — {t('linkCentre.centre.detail.leadsDef')}</dd></div>
          <div><dt className="t-caption">{t('linkCentre.centre.rate')}</dt><dd><b dir="ltr">{rateText}</b> — {t('linkCentre.centre.detail.rateDef')}</dd></div>
          {link.link_source && <div><dt className="t-caption">{t('linkCentre.source.declared')}</dt><dd>{[link.link_source.platform, link.link_source.campaign].filter(Boolean).join(' · ') || '—'}{link.provider_campaign_matched ? ` · ${t('linkCentre.source.matched')}` : ''}</dd></div>}
        </dl>
        <div className="mt-3"><AdUrlTemplates uuid={link.id} /></div>
      </DetailSheet>
    </>
  )
}
