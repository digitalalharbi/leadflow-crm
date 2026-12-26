import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow, MetricStrip } from '@/components/ui'
import { Fragment } from 'react'
import { ContentTraits } from './ContentTraits'
import { ExportButton } from './ExportButton'
import { ChangePill } from '@/components/boards'
import { pctChange } from '@/components/boards/boardMath'
import { Link } from 'react-router-dom'
import { useAdDiscovery, type DiscoveryContent } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'

const PARTS = ['verified', 'inferred', 'unattributed', 'none'] as const

/** Under one content: how sure its attribution is (each part opens its list) and every platform's claim beside what we received. */
function ContentDetail({ c }: { c: DiscoveryContent }) {
  const { t, i18n } = useTranslation()
  const fmt = (n: number) => formatNumber(n, i18n.language)

  if (!c.attribution && !c.by_platform) return null

  return (
    <div className="mt-1 flex min-w-0 flex-wrap gap-x-3 gap-y-1 text-[0.8125rem]" data-testid="content-detail">
      {c.attribution && PARTS.map((k) => (
        <Link key={k} to={c.attribution![k].href} data-testid={`content-attr-${k}`} className="inline-flex min-w-0 items-center gap-1 text-[var(--color-ink-muted)] hover:text-[var(--brand)]">
          <span className="truncate">{t(`adAnalysis.attribution.${k}`)}</span><b className="tabular-nums" dir="ltr">{fmt(c.attribution![k].count)}</b>
        </Link>
      ))}
      {c.by_platform?.map((p) => (
        <span key={p.platform} data-testid="content-claim" className="inline-flex min-w-0 items-center gap-1 text-[var(--color-ink-muted)]">
          <span className="truncate">{t(`platforms.${p.platform}`, { defaultValue: p.platform })}</span>
          <b className="tabular-nums" dir="ltr">{p.claimed === null ? '—' : fmt(p.claimed)} → {fmt(p.received)}</b>
        </span>
      ))}
      {c.asset_claims && c.asset_claims.value === null && <span data-testid="content-asset-claims" className="text-[var(--color-ink-subtle)]" title={t(`adAnalysis.reason.${c.asset_claims.reason ?? 'not_provided'}`, { defaultValue: '' })}>{t('adAnalysis.assetClaims')} —</span>}
    </div>
  )
}

/**
 * What the ad data says to look at, from the server: sources whose qualified share is under half of the workspace's own,
 * content shared by several ads (with how far its click-through fell), and how people arrived: attributed, direct or
 * unknown. Direct is how people come; unknown is what we cannot know. They are never one figure.
 */
export function DiscoveryPanel({ days, compare = false }: { days: number; compare?: boolean }) {
  const { t, i18n } = useTranslation()
  const q = useAdDiscovery(days, compare)
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const d = q.data

  if (!d || (d.origin_split.total === 0 && d.unqualified_sources.length === 0 && d.content.length === 0)) return null
  const o = d.origin_split
  const before = compare ? (d.previous?.origin_split ?? null) : undefined
  const pill = (k: 'attributed' | 'direct' | 'unknown') => (compare ? <ChangePill change={pctChange(o[k].count, before?.[k])} invert={k === 'unknown'} /> : undefined)

  return (
    <div className="space-y-2" data-testid="ad-discovery">
      <div className="flex justify-end"><ExportButton path="/ad-discovery/export" params={{ days }} filename="ad-discovery.csv" testId="discovery-export" /></div>
      <MetricStrip testId="origin-split" items={[
        { key: 'attributed', label: t('adAnalysis.origin.attributed'), value: fmt(o.attributed.count), extra: pill('attributed'), href: o.attributed.href, tone: 'good' },
        { key: 'direct', label: t('adAnalysis.origin.direct'), value: fmt(o.direct.count), extra: pill('direct'), href: o.direct.href },
        { key: 'unknown', label: t('adAnalysis.origin.unknown'), value: fmt(o.unknown.count), extra: pill('unknown'), href: o.unknown.href, tone: o.unknown.count > 0 ? 'warn' : 'neutral' },
      ]} />
      {d.unqualified_sources.length > 0 && (
        <CompactList testId="unqualified-sources" label={t('adAnalysis.unqualifiedTitle')}>
          {d.unqualified_sources.map((s) => (
            <CompactRow key={s.source} testId="unqualified-source" tone="warn" mark={t('adAnalysis.unqualified')}
              title={t(`platforms.${s.source}`, { defaultValue: s.source })}
              subtitle={`${t('adAnalysis.qualifiedShare')} ${s.qualified_share === null ? '—' : `${fmt(s.qualified_share)}٪`} / ${s.workspace_share === null ? '—' : `${fmt(s.workspace_share)}٪`}`}
              figure={fmt(s.leads)} href={s.href} />
          ))}
        </CompactList>
      )}
      {d.content.length > 0 && (
        <CompactList testId="shared-content" label={t('adAnalysis.contentTitle')}>
          {d.content.map((c) => (
            <Fragment key={c.creative_id}>
            <CompactRow testId="shared-content-row" tone={c.fatigue !== null && c.fatigue >= 30 ? 'warn' : 'neutral'} mark={t('adAnalysis.content')}
              title={c.name ?? c.creative_id}
              subtitle={`${t('adAnalysis.adsCount', { count: c.ads })} · ${t('adAnalysis.fatigue')} ${c.fatigue === null ? '—' : `${fmt(c.fatigue)}٪`}`}
              figure={fmt(c.leads)} href={c.href} />
            <li className="min-w-0 border-b border-[var(--color-border)] px-[var(--row-px)] pb-1.5 last:border-b-0"><ContentDetail c={c} /></li>
            </Fragment>
          ))}
        </CompactList>
      )}
      <ContentTraits days={days} />
    </div>
  )
}
