import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link2, RefreshCw, Rows3, Wrench } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards/FilterChips'
import { Card, CardBody, CardHeader, ErrorState, Skeleton } from '@/components/ui'
import { fetchAttributionGaps, type GapAction, type GapReason } from '@/features/dataRepairs'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'

const COLOR: Record<GapReason, string> = {
  fixable_payload: 'var(--color-success)', fixable_structure: 'var(--chart-1)', ids_not_synced: 'var(--color-warning)',
  partial_names: 'var(--chart-3, var(--color-warning))', no_attribution_keys: 'var(--color-danger)', empty_payload: 'var(--color-ink-subtle)',
}
const ICON: Record<GapAction, typeof Link2> = { repair: Wrench, sync_account: RefreshCw, fix_feed: Rows3, create_link: Link2 }

/**
 * Why paid leads have no campaign, as one bar: how many a machine can settle from what is stored, how many wait for the account to
 * sync, and how many the source never described. Counts and field names only. What cannot be known stays unknown.
 */
export function AttributionGapsBoard() {
  const { t } = useTranslation()
  const translateError = useApiError()
  const [platform, setPlatform] = useState('')
  const { data, isLoading, isError, error, refetch } = useQuery({ queryKey: ['attribution-gaps', platform], queryFn: () => fetchAttributionGaps(platform || null), staleTime: 60_000 })

  if (isLoading) return <Skeleton className="h-40" />
  if (isError || !data) return <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>

  const platforms = Object.keys(data.by_platform)
  if (data.total === 0 && platforms.length === 0 && platform === '') return null

  const read = Math.max(1, data.sampled)

  return (
    <Card data-testid="attribution-gaps">
      <CardHeader title={t('dataQuality.repairs.gaps.title')} description={t('dataQuality.repairs.gaps.count', { total: formatNumber(data.total), sampled: formatNumber(data.sampled) })} />
      <CardBody className="space-y-3">
        <FilterChips label={t('dataQuality.repairs.gaps.platform')} allLabel={t('dataQuality.repairs.gaps.all')} value={platform} onChange={setPlatform} testId="gap-platform"
          options={platforms.map((p) => ({ key: p, label: `${t(`hub.sources.providers.${p}`, { defaultValue: p })} · ${formatNumber(data.by_platform[p])}` }))} />

        <div className="flex h-3 w-full overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" role="img" aria-label={t('dataQuality.repairs.gaps.title')} data-testid="gap-bar">
          {data.reasons.filter((r) => r.count > 0).map((r) => <span key={r.reason} style={{ width: `${(r.count / read) * 100}%`, background: COLOR[r.reason] }} title={`${t(`dataQuality.repairs.gaps.reason.${r.reason}`)}: ${r.count}`} />)}
        </div>

        <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
          {data.reasons.filter((r) => r.count > 0).map((r) => {
            const Icon = ICON[r.action]

            return (
              <li key={r.reason} className="flex min-w-0 items-center gap-2 rounded-xl border border-[var(--color-line)] p-2" data-testid="gap-reason" data-reason={r.reason}>
                <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ background: COLOR[r.reason] }} />
                <span className="min-w-0 flex-1 truncate" title={t(`dataQuality.repairs.gaps.reason.${r.reason}`)}>{t(`dataQuality.repairs.gaps.reason.${r.reason}`)}</span>
                <span className="tabular font-bold">{formatNumber(r.count)}</span>
                <span title={t(`dataQuality.repairs.gaps.action.${r.action}`)} className="text-[var(--color-ink-subtle)]"><Icon className="size-4" aria-label={t(`dataQuality.repairs.gaps.action.${r.action}`)} /></span>
              </li>
            )
          })}
        </ul>

        {Object.keys(data.by_provider).length > 0 && (
          <div className="flex flex-wrap items-center gap-1.5" data-testid="gap-providers">
            <span className="t-caption">{t('dataQuality.repairs.gaps.sources')}</span>
            {Object.entries(data.by_provider).map(([p, n]) => <span key={p} className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem]" dir="ltr">{p} · {formatNumber(n)}</span>)}
          </div>
        )}

        {data.payload_keys.length > 0 && (
          <div className="flex flex-wrap items-center gap-1.5" data-testid="gap-keys">
            <span className="t-caption">{t('dataQuality.repairs.gaps.keys')}</span>
            {data.payload_keys.map((k) => <span key={k.key} className="max-w-40 truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem]" dir="ltr" title={k.key}>{k.key} · {k.count}</span>)}
          </div>
        )}
      </CardBody>
    </Card>
  )
}
