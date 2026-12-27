import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { useAdContentTraits, type TraitKey } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'

const KEYS: TraitKey[] = ['format', 'cta', 'length']

/**
 * Content compared by what is stored about it: its format, its call to action and how long its text is (video length, placement
 * and landing page are not stored, so they are not here). The figure is the leads that came through those ads and opens the
 * list; the qualified share is a dash when nobody came.
 */
export function ContentTraits({ days }: { days: number }) {
  const { t, i18n } = useTranslation()
  const [key, setKey] = useState<TraitKey>('format')
  const q = useAdContentTraits(days)
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const rows = q.data?.[key] ?? []

  if (!q.data || KEYS.every((k) => q.data[k].length === 0)) return null

  return (
    <div className="space-y-2" data-testid="content-traits">
      <OptionChips label={t('adAnalysis.traits.title')} testId="traits-key" value={key} onChange={(k) => k && setKey(k as TraitKey)} options={KEYS.map((k) => ({ key: k, label: t(`adAnalysis.traits.${k}`) }))} />
      <CompactList testId="traits-rows" label={t('adAnalysis.traits.title')}>
        {rows.length === 0 && <CompactRow testId="trait-row" mark={t(`adAnalysis.traits.${key}`)} title="—" figure="" />}
        {rows.map((r) => (
          <CompactRow key={r.value} testId="trait-row" tone="brand" mark={t(`adAnalysis.traits.${key}`)}
            title={key === 'cta' ? r.value : t(`adAnalysis.traitValue.${key}.${r.value}`, { defaultValue: r.value })}
            subtitle={`${t('adAnalysis.adsCount', { count: r.ads })} · ${t('adAnalysis.qualifiedShare')} ${r.qualified_rate === null ? '—' : `${fmt(r.qualified_rate)}٪`}`}
            figure={fmt(r.leads)} href={r.leads > 0 ? r.href : undefined} />
        ))}
      </CompactList>
    </div>
  )
}
