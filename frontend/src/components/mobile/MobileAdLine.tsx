import { ChevronLeft, ChevronRight } from 'lucide-react'
import { Fragment } from 'react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import type { Lead } from '@/types/api'

/**
 * Where this lead came from, on one line: campaign > ad set > ad. A step with the platform's id opens the list of leads that
 * carry it; a step with only a name is shown, not linked (a list we cannot filter would be a lie). A lead with no ad shows
 * nothing: no empty card. The form's answers live in the details sheet, not here.
 */
export function MobileAdLine({ lead }: { lead: Lead }) {
  const { t, i18n } = useTranslation()
  const Sep = i18n.dir() === 'rtl' ? ChevronLeft : ChevronRight
  const steps = [
    { key: 'campaign', name: lead.campaign_name, to: lead.campaign_id ? `/leads?campaign_id=${encodeURIComponent(lead.campaign_id)}` : null },
    { key: 'ad_set', name: lead.adset_name, to: lead.adset_id ? `/leads?adset_id=${encodeURIComponent(lead.adset_id)}` : null },
    { key: 'ad', name: lead.ad_name, to: lead.ad_id ? `/leads?ad_id=${encodeURIComponent(lead.ad_id)}` : null },
  ].filter((s) => s.name)
  if (steps.length === 0) return null

  const chip = 'pressable block min-h-9 max-w-full min-w-0 truncate leading-9 rounded-full bg-[var(--color-chrome-fill)] px-2.5 text-[0.8125rem] font-medium'

  return (
    <section className="space-y-1.5 rounded-2xl border border-[var(--color-line)] bg-[var(--color-surface)] p-2.5" data-testid="mobile-ad-line">
      {steps.length > 0 && (
        <ol className="flex min-w-0 flex-nowrap items-center gap-1" data-testid="mobile-ad-chain" aria-label={t('mobileAd.title')}>
          {steps.map((s, i) => (
            <Fragment key={s.key}>
              {i > 0 && <Sep className="size-3.5 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />}
              <li className="min-w-0 shrink">
                {s.to
                  ? <Link to={s.to} className={chip} title={`${t(`mobileAd.${s.key}`)}: ${s.name}`} data-testid={`mobile-ad-${s.key}`}>{s.name}</Link>
                  : <span className={chip} title={`${t(`mobileAd.${s.key}`)}: ${s.name}`} data-testid={`mobile-ad-${s.key}`}>{s.name}</span>}
              </li>
            </Fragment>
          ))}
        </ol>
      )}
    </section>
  )
}
