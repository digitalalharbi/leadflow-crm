import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui'
import type { AdAttribution as Attribution } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'
import type { Tone } from '@/components/visual/tones'

const PARTS: { key: keyof Attribution['classes']; tone: Tone }[] = [
  { key: 'verified', tone: 'good' },
  { key: 'inferred', tone: 'warn' },
  { key: 'unattributed', tone: 'neutral' },
  { key: 'none', tone: 'neutral' },
]

/**
 * What arrived and how sure we are of it: every registration, the unique people among them, then those people split by
 * the strength of the evidence. The parts add up to the unique count and each opens its own list; no registrations recorded is a dash.
 */
export function AdAttribution({ data }: { data: Attribution | undefined }) {
  const { t, i18n } = useTranslation()
  const fmt = (n: number) => formatNumber(n, i18n.language)

  if (!data || data.unique.count === 0) return null

  return (
    <CompactList testId="ad-attribution" label={t('adAnalysis.attribution.title')}>
      <CompactRow testId="attr-registrations" mark={t('adAnalysis.attribution.arrived')} tone="brand" title={t('adAnalysis.registrations')} subtitle={data.duplicates ? t('adAnalysis.attribution.duplicates', { count: data.duplicates }) : null} figure={data.registrations === null ? '—' : fmt(data.registrations)} />
      <CompactRow testId="attr-unique" mark={t('adAnalysis.attribution.unique')} tone="brand" title={t('adAnalysis.attribution.uniqueTitle')} figure={fmt(data.unique.count)} href={data.unique.href} />
      {PARTS.map(({ key, tone }) => (
        <CompactRow key={key} testId={`attr-${key}`} mark={t(`adAnalysis.attribution.${key}`)} tone={tone} title={t(`adAnalysis.attribution.${key}Why`)} figure={fmt(data.classes[key].count)} href={data.classes[key].count > 0 ? data.classes[key].href : undefined} />
      ))}
    </CompactList>
  )
}
