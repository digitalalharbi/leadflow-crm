import { useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, BarChart3, Pause, Users, Wrench } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { MetricPill } from '@/components/ui'
import { formatNumber } from '@/lib/format'
import { leadsHref } from '@/lib/linkLists'
import type { WeakCampaign, WeakLink } from '@/features/tracking'
import type { LinkCardActions } from './LinkStateCard'

const pct = (v: number | null) => (v === null ? '—' : `${v < 10 ? v.toFixed(1) : Math.round(v)}%`)
const btn = 'pressable inline-flex min-h-9 items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-3 text-[0.875rem] font-semibold'

/**
 * The one link (and the one campaign) most worth acting on, with the action beside it: the leads it did bring, its analytics,
 * the destination to fix, and pausing — which is always asked twice, because a live link must not go dark by a stray tap.
 * Nothing is drawn when nothing is that weak.
 */
export function WeakestPanel({ weak, campaign, range, actions, canEdit, onShowCampaigns, onAnalytics }: {
  weak: WeakLink | null
  campaign: WeakCampaign | null
  range: { from: string; to: string }
  actions: (id: string) => LinkCardActions | null
  canEdit: boolean
  onShowCampaigns?: () => void
  onAnalytics?: (id: string) => void
}) {
  const { t, i18n } = useTranslation()
  const [confirming, setConfirming] = useState(false)
  if (!weak && !campaign) return null
  // The server may name a link beyond the page the screen loaded: its list and its analytics still open; editing needs the row.
  const a = weak ? actions(weak.id) : null

  return (
    <section className="flex min-w-0 flex-wrap items-stretch gap-2 rounded-[var(--radius-card)] border border-[color-mix(in_srgb,var(--color-warning)_45%,transparent)] bg-[color-mix(in_srgb,var(--color-warning)_8%,var(--color-surface))] p-3" data-testid="weakest-panel">
      {weak && (
        <div className="flex min-w-0 flex-1 basis-64 flex-col gap-2" data-testid="weakest-link">
          <div className="flex min-w-0 items-center gap-2">
            <AlertTriangle className="size-5 shrink-0 text-[var(--color-warning)]" aria-hidden />
            <span className="t-caption shrink-0">{t('linkCentre.weakest.link')}</span>
            <b className="min-w-0 truncate" title={weak.name}>{weak.name}</b>
          </div>
          <div className="flex flex-wrap items-center gap-1.5">
            <MetricPill label={t('tracking.stat.clicks')} value={formatNumber(weak.clicks, i18n.language)} />
            <MetricPill tone="bad" label={t('linkCentre.centre.rate')} value={pct(weak.rate)} testId="weakest-rate" />
            <MetricPill label={t('linkCentre.weakest.average')} value={pct(weak.average)} />
          </div>
          <p className="t-caption" data-testid="weakest-reason">{t(weak.reason === 'no_leads' ? 'linkCentre.weakest.noLeads' : 'linkCentre.weakest.below')}</p>
          <div className="mt-auto flex flex-wrap items-center gap-1.5">
            <Link to={leadsHref({ linkId: weak.id, range }, 'leads') ?? '/leads'} className={btn} data-testid="weakest-leads"><Users className="size-4" aria-hidden />{t('linkCentre.weakest.leads')}</Link>
            <button type="button" className={btn} onClick={() => (a ? a.onAnalytics() : onAnalytics?.(weak.id))} data-testid="weakest-analytics"><BarChart3 className="size-4" aria-hidden />{t('hub.analytics.title')}</button>
            {canEdit && a && <button type="button" className={btn} onClick={a.onEdit} data-testid="weakest-fix"><Wrench className="size-4" aria-hidden />{t('linkCentre.weakest.fix')}</button>}
            {canEdit && a && (confirming ? (
              <span className="inline-flex items-center gap-1" data-testid="weakest-confirm">
                <button type="button" className="pressable min-h-9 rounded-full bg-[var(--color-danger)] px-3 text-[0.875rem] font-bold text-white" onClick={() => { setConfirming(false); a?.onToggle() }} data-testid="weakest-pause-confirm">{t('linkCentre.centre.confirmPause')}</button>
                <button type="button" className={btn} onClick={() => setConfirming(false)}>{t('common.cancel')}</button>
              </span>
            ) : <button type="button" className={btn} onClick={() => setConfirming(true)} data-testid="weakest-pause"><Pause className="size-4" aria-hidden />{t('linkCentre.centre.pause')}</button>)}
          </div>
        </div>
      )}
      {campaign && (
        <div className="flex min-w-0 flex-1 basis-64 flex-col gap-2" data-testid="weakest-campaign">
          <div className="flex min-w-0 items-center gap-2">
            <AlertTriangle className="size-5 shrink-0 text-[var(--color-warning)]" aria-hidden />
            <span className="t-caption shrink-0">{t('linkCentre.weakest.campaign')}</span>
            <b className="min-w-0 truncate" title={campaign.name}>{campaign.name}</b>
          </div>
          <div className="flex flex-wrap items-center gap-1.5">
            <MetricPill label={t('tracking.stat.clicks')} value={formatNumber(campaign.clicks, i18n.language)} />
            <MetricPill label={t('tracking.stat.leads')} value={formatNumber(campaign.leads, i18n.language)} />
            <MetricPill tone="bad" label={t('linkCentre.centre.rate')} value={pct(campaign.rate)} />
          </div>
          {onShowCampaigns && <button type="button" className={`${btn} mt-auto self-start`} onClick={onShowCampaigns} data-testid="weakest-campaign-open">{t('linkCentre.weakest.openCampaign')}</button>}
        </div>
      )}
    </section>
  )
}
