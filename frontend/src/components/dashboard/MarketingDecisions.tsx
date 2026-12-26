import { useMemo } from 'react'
import { useTranslation } from 'react-i18next'
import { DecisionCard } from '@/components/ui/DecisionCard'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import type { CampaignQualityRow } from '@/types/api'

/** A campaign needs this many leads before a rate says anything: three leads at 0% is noise, not a verdict. */
export const MIN_LEADS = 10

export interface MarketingDecision {
  key: 'weak_quality' | 'slow_contact' | 'costly'
  row: CampaignQualityRow
}

/**
 * The three decisions a marketing manager takes in the morning, derived from the server's per-campaign aggregates (the
 * same rows the campaigns page reads): which campaign brings the people who do not qualify, which one is left
 * uncontacted, which one costs the most per lead. Campaigns under MIN_LEADS are never ranked, and cost is only
 * ranked among campaigns somebody actually costed: absent is not free.
 */
export function marketingDecisions(rows: CampaignQualityRow[] | null | undefined): MarketingDecision[] {
  const pool = (rows ?? []).filter((r) => r.leads >= MIN_LEADS)
  const out: MarketingDecision[] = []
  const weak = [...pool].sort((a, b) => a.qualification_rate - b.qualification_rate)[0]
  if (weak) out.push({ key: 'weak_quality', row: weak })
  const slow = [...pool].sort((a, b) => a.contact_rate - b.contact_rate)[0]
  if (slow) out.push({ key: 'slow_contact', row: slow })
  const costed = pool.filter((r) => r.cost_per_lead !== null).sort((a, b) => (b.cost_per_lead as number) - (a.cost_per_lead as number))[0]
  if (costed) out.push({ key: 'costly', row: costed })

  return out
}

const pct = (v: number) => Math.round(v * (v <= 1 ? 100 : 1))

export function MarketingDecisions({ rows, currency = 'SAR' }: { rows: CampaignQualityRow[] | null | undefined; currency?: string }) {
  const { t, i18n } = useTranslation()
  const decisions = useMemo(() => marketingDecisions(rows), [rows])
  if (decisions.length === 0) return null

  return (
    <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3" data-testid="marketing-decisions">
      {decisions.map(({ key, row }) => {
        const figure = key === 'weak_quality' ? `${pct(row.qualification_rate)}%`
          : key === 'slow_contact' ? `${pct(row.contact_rate)}%`
            : formatMoneyCompact(row.cost_per_lead, currency, i18n.language)

        return (
          <li key={key} className="min-w-0">
            <DecisionCard
              testId={`marketing-${key}`}
              title={row.campaign}
              what={<span><b className="tabular-nums" dir="ltr">{figure}</b> <span className="text-[var(--color-ink-muted)]">{t(`home.marketing.what.${key}`, { leads: formatNumber(row.leads, i18n.language) })}</span></span>}
              why={t(`home.marketing.why.${key}`)}
              action={{ label: t('home.marketing.open'), href: `/leads?campaign_name=${encodeURIComponent(row.campaign)}` }}
              owner={t('home.marketing.owner')}
              severity={key === 'costly' ? 'medium' : 'high'}
              compact
              dense
              className="h-full"
            />
          </li>
        )
      })}
    </ul>
  )
}
