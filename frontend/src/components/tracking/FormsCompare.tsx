import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow, DetailSheet } from '@/components/ui'
import { fetchFormsCompare, type FormCompareRow, type FormCompareSplit } from '@/features/hub'
import { formatNumber } from '@/lib/format'

/** Every form side by side (customers, qualified, won, complete) and, one press away, the same form by platform and by campaign. */
export function FormsCompare({ days = 30 }: { days?: number }) {
  const { t, i18n } = useTranslation()
  const [picked, setPicked] = useState<FormCompareRow | null>(null)
  const { data } = useQuery({ queryKey: ['forms-compare', days], queryFn: () => fetchFormsCompare(days) })
  const n = (v: number | null | undefined) => (v === null || v === undefined ? '—' : formatNumber(v, i18n.language))
  const pct = (v: number | null | undefined) => (v === null || v === undefined ? '—' : `${n(v)}%`)
  const rows = data?.forms ?? []

  if (rows.length < 2) return null

  const split = (title: string, list: FormCompareSplit[]) => list.length > 0 && (
    <div data-testid={`forms-compare-${title}`}>
      <h4 className="t-caption mb-1">{t(`hub.answers.by.${title}`)}</h4>
      <CompactList>
        {list.map((s) => <CompactRow key={s.key ?? 'none'} title={s.key ? t(`platforms.${s.key}`, { defaultValue: s.key }) : t('tracking.noValue')} subtitle={`${pct(s.qualified_rate)} · ${pct(s.won_rate)}`} figure={n(s.leads)} />)}
      </CompactList>
    </div>
  )

  return (
    <div data-testid="forms-compare">
      <CompactList label={t('hub.answers.compare')}>
        {rows.map((f) => (
          <CompactRow key={f.id} testId={`forms-compare-${f.id}`} title={f.name} subtitle={`${t('hub.answers.qualified')} ${pct(f.qualified_rate)} · ${t('hub.answers.won')} ${pct(f.won_rate)} · ${t('hub.answers.completeness')} ${pct(f.completeness)}`}
            figure={n(f.unique)} onOpen={() => setPicked(f)} />
        ))}
      </CompactList>
      <DetailSheet open={picked !== null} onClose={() => setPicked(null)} title={picked?.name ?? ''} testId="forms-compare-sheet">
        {picked && <div className="space-y-3">{split('platform', picked.platforms)}{split('campaign', picked.campaigns)}</div>}
      </DetailSheet>
    </div>
  )
}
