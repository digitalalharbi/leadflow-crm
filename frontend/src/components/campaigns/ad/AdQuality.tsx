import { Fragment } from 'react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui'
import { useAdHierarchy, useAdKpis, type AdKpiRow } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'

type Level = 'campaign' | 'ad_set' | 'ad' | 'content' | 'form'

/** Each step and the list that opens exactly the people it counts (the funnel's own filters); not reached has no list, so it has no link. */
const STEPS: { key: string; filter: Record<string, string | string[]> }[] = [
  { key: 'contacted', filter: { funnel: 'contacted' } },
  { key: 'qualified', filter: { funnel: 'qualified' } },
  { key: 'opportunities', filter: { funnel: 'opportunity' } },
  { key: 'visits', filter: { funnel: 'visit' } },
  { key: 'reservations', filter: { funnel: 'reservation' } },
  { key: 'won', filter: { funnel: 'won' } },
  { key: 'lost', filter: { 'status[]': 'lost' } },
]

function href(hier: Record<string, string>, filter: Record<string, string | string[]>, from: string, to: string) {
  const p = new URLSearchParams({ date_from: from, date_to: to, ...Object.fromEntries(Object.entries(hier).map(([k, v]) => [`hier[${k}]`, v])) })
  Object.entries(filter).forEach(([k, v]) => p.append(k, String(v)))

  return `/leads?${p.toString()}`
}

type Cells = Record<string, { value: number | null }>

function LevelRow({ level, name, hier, cells, from, to }: { level: Level; name: string; hier: Record<string, string>; cells: Cells | undefined; from: string; to: string }) {
  const { t, i18n } = useTranslation()
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const leads = cells?.leads?.value ?? null

  return (
    <Fragment>
      <CompactRow testId={`ad-quality-${level}`} mark={t(`adAnalysis.level.${level}`)} tone="brand" title={name} figure={leads === null ? '—' : fmt(leads)} href={leads ? href(hier, {}, from, to) : undefined} />
      <li className="min-w-0 border-b border-[var(--color-border)] px-[var(--row-px)] pb-1.5 last:border-b-0">
        <div className="flex min-w-0 flex-wrap gap-x-3 gap-y-1 text-[0.8125rem]">
          {STEPS.map(({ key, filter }) => {
            const v = cells?.[key]?.value ?? null
            const body = <><span className="truncate">{t(`adAnalysis.quality.${key}`)}</span><b className="tabular-nums" dir="ltr">{v === null ? '—' : fmt(v)}</b></>

            return v ? (
              <Link key={key} to={href(hier, filter, from, to)} data-testid={`ad-quality-${level}-${key}`} className="inline-flex min-w-0 items-center gap-1 text-[var(--color-ink-muted)] hover:text-[var(--brand)]">{body}</Link>
            ) : (
              <span key={key} data-testid={`ad-quality-${level}-${key}`} className="inline-flex min-w-0 items-center gap-1 text-[var(--color-ink-subtle)]">{body}</span>
            )
          })}
        </div>
      </li>
    </Fragment>
  )
}

/**
 * The quality of the leads at each level the ad sits in: its campaign, its ad set and itself. Every step is the funnel's own
 * count and opens the list it counts; a level with no figure shows a dash and a level the platform never gave is not drawn.
 */
export function AdQuality({ source, adId, from, to }: { source: string; adId: string; from: string; to: string }) {
  const { t } = useTranslation()
  const own = { source, ad: adId }
  const campaign = useAdHierarchy('campaign', own).data?.find((r) => r.id)
  const adSet = useAdHierarchy('ad_set', own).data?.find((r) => r.id)
  const period = { from, to }
  const content = useAdHierarchy('content', own, period).data?.find((r) => r.id)
  const form = useAdHierarchy('form', own, period).data?.find((r) => r.id)
  const kc = useAdKpis('campaign', from, to).data
  const ks = useAdKpis('ad_set', from, to).data
  const ka = useAdKpis('ad', from, to).data
  const pick = (rows: AdKpiRow[] | undefined, id: string | undefined | null) => rows?.find((r) => r.external_id === id)

  const ad = pick(ka, adId)
  // Content and form come from the hierarchy rows (the funnel's own count at that step); the others from M5's ad-kpis cells.
  const fromHier = (r: { leads: number; quality?: Record<string, number> | null }): Cells => ({ leads: { value: r.leads }, ...Object.fromEntries(Object.entries(r.quality ?? {}).map(([k, v]) => [k, { value: v }])) })
  const levels: { level: Level; name: string; hier: Record<string, string>; cells: Cells | undefined }[] = [
    ...(campaign?.id ? [{ level: 'campaign' as const, name: campaign.name ?? campaign.id, hier: { source, campaign: campaign.id }, cells: pick(kc, campaign.id)?.kpis }] : []),
    ...(adSet?.id ? [{ level: 'ad_set' as const, name: adSet.name ?? adSet.id, hier: { source, ad_set: adSet.id }, cells: pick(ks, adSet.id)?.kpis }] : []),
    ...(content?.id ? [{ level: 'content' as const, name: content.name ?? content.id, hier: { source, content: content.id }, cells: fromHier(content) }] : []),
    ...(form?.id ? [{ level: 'form' as const, name: form.name ?? form.id, hier: { source, form: form.id }, cells: fromHier(form) }] : []),
    { level: 'ad', name: ad?.name ?? adId, hier: own, cells: ad?.kpis },
  ]

  return (
    <CompactList testId="ad-quality" label={t('adAnalysis.quality.title')}>
      {levels.map((l) => <LevelRow key={l.level} {...l} from={from} to={to} />)}
    </CompactList>
  )
}
