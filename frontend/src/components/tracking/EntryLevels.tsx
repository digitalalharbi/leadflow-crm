import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui'
import { fetchEntryLevels } from '@/features/tracking'
import { formatNumber } from '@/lib/format'

const TONE = { qr: 'brand', link: 'brand', form: 'brand', platform: 'good', marked: 'neutral', direct: 'neutral', unknown: 'warn' } as const

/**
 * The door each customer came through, in one list that adds up to the customers: QR, link, our form or page, the platform's own form,
 * marks only, direct, unknown. Direct (no mark at all, names no platform) and unknown (names a platform, traced no further) are not the same word.
 */
export function EntryLevels({ days }: { days: number }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery({ queryKey: ['tracking-entry', days], queryFn: () => fetchEntryLevels(days) })
  const n = (v: number | null | undefined) => (v === null || v === undefined ? '—' : formatNumber(v, i18n.language))
  const pct = (v: number | null | undefined) => (v === null || v === undefined ? '—' : `${n(v)}%`)

  if (!data?.levels || data.total === 0) return null

  return (
    <div className="space-y-2" data-testid="entry-levels">
      <CompactList label={t('linkCentre.entry.title')} testId="entry-levels-list">
        {data.levels.filter((l) => l.leads > 0).map((l) => (
          <CompactRow key={l.key} testId={`entry-${l.key}`} tone={TONE[l.key]} mark={t(`linkCentre.entry.level.${l.key}`)} title={t(`linkCentre.entry.level.${l.key}`)}
            subtitle={t(`linkCentre.entry.def.${l.key}`)} href={l.href} figure={`${n(l.leads)} · ${pct(l.share)}`} />
        ))}
      </CompactList>
      {(data.pages ?? []).length > 0 && (
        <CompactList testId="entry-pages" label={t('linkCentre.entry.pages')}>
          {(data.pages ?? []).map((p) => (
            <CompactRow key={p.id ?? p.name} testId={`entry-page-${p.id}`} tone={p.utm_rate !== null && p.utm_rate < 50 ? 'warn' : 'good'} mark={t('linkCentre.entry.level.form')} title={p.name ?? '—'}
              subtitle={`UTM ${pct(p.utm_rate)} · ${t('linkCentre.entry.clickId')} ${pct(p.click_id_rate)}`} figure={n(p.leads)} />
          ))}
        </CompactList>
      )}
      {(data.click_ids.length > 0 || data.utm.rate !== null) && (
        <CompactList testId="entry-marks">
          {data.click_ids.map((c) => (
            <CompactRow key={c.platform} testId={`entry-click-${c.platform}`} tone={c.rate !== null && c.rate < 50 ? 'warn' : 'good'} mark={c.click_id} title={t(`platforms.${c.platform}`, { defaultValue: c.platform })}
              subtitle={`${c.click_id} · ${n(c.with_id)}/${n(c.leads)}`} figure={pct(c.rate)} />
          ))}
          {data.utm.rate !== null && <CompactRow testId="entry-utm" tone={data.utm.rate < 50 ? 'warn' : 'good'} mark="UTM" title="UTM" subtitle={`${n(data.utm.complete)}/${n(data.utm.leads)}`} figure={pct(data.utm.rate)} />}
        </CompactList>
      )}
    </div>
  )
}
