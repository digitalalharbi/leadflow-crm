import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft, CheckCircle2, Eye, Link2, Loader2, RefreshCw, Rows3, Wrench, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards/FilterChips'
import { Card, CardBody, CardHeader, ErrorState, Skeleton } from '@/components/ui'
import { applyAttributionRun, fetchAttributionGaps, fetchAttributionRunPreview, type AttributionRunPreview, type GapAction, type GapReason } from '@/features/dataRepairs'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'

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

        <AttributionRun platform={platform || null} />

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

const CLASS_COLOR: Record<'matched' | 'enriched' | 'unmatched' | 'duplicate', string> = {
  matched: 'var(--color-success)', enriched: 'var(--chart-1)', unmatched: 'var(--color-ink-subtle)', duplicate: 'var(--color-warning)',
}

/**
 * Preview, then apply: what re-attributing from stored evidence would do, counted, with the campaign totals before and after.
 * Nothing is written by the preview. Applying is two presses (apply, then confirm) and only for those who may repair; a row with
 * no evidence stays unknown.
 */
function AttributionRun({ platform }: { platform: string | null }) {
  const { t } = useTranslation()
  const translateError = useApiError()
  const toast = useUi((s) => s.toast)
  const queryClient = useQueryClient()
  const [preview, setPreview] = useState<AttributionRunPreview | null>(null)
  const [confirming, setConfirming] = useState(false)

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['attribution-gaps'] })
    void queryClient.invalidateQueries({ queryKey: ['repairs'] })
    void queryClient.invalidateQueries({ queryKey: ['data-quality'] })
  }

  const run = useMutation({
    mutationFn: () => fetchAttributionRunPreview(platform),
    onSuccess: (p) => { setPreview(p); setConfirming(false) },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const apply = useMutation({
    mutationFn: (p: AttributionRunPreview) => applyAttributionRun(platform, p.token),
    onSuccess: (r) => {
      toast(t('dataQuality.repairs.run.done', { count: r.applied }), 'success')
      setPreview(null)
      setConfirming(false)
      refresh()
    },
    onError: (e) => { toast(translateError(e), 'error'); setPreview(null); setConfirming(false) },
  })

  if (!preview) {
    return (
      <button type="button" data-testid="run-preview" disabled={run.isPending} onClick={() => run.mutate()}
        className="pressable inline-flex items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-3 py-1.5 text-[0.875rem] font-medium disabled:opacity-60">
        {run.isPending ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Eye className="size-4" aria-hidden />}
        {t('dataQuality.repairs.run.preview')}
      </button>
    )
  }

  const c = preview.counts
  const writes = c.matched + c.enriched
  const b = preview.effect.before
  const a = preview.effect.after

  return (
    <div className="space-y-2 rounded-xl border border-[var(--color-line)] p-3" data-testid="run-panel">
      <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
        {(['matched', 'enriched', 'unmatched', 'duplicate'] as const).map((k) => (
          <div key={k} className="flex min-w-0 items-center gap-2 rounded-lg bg-[var(--color-chrome-fill)] p-2" data-testid={`run-${k}`}>
            <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ background: CLASS_COLOR[k] }} />
            <span className="min-w-0 flex-1 truncate" title={t(`dataQuality.repairs.run.${k}`)}>{t(`dataQuality.repairs.run.${k}`)}</span>
            <span className="tabular font-bold">{formatNumber(c[k])}</span>
          </div>
        ))}
      </div>

      <div className="flex flex-wrap items-center gap-2" data-testid="run-effect">
        <span className="t-caption">{t('dataQuality.repairs.run.unknown')}</span>
        <span className="tabular font-bold">{formatNumber(b.unknown)}</span>
        <ArrowLeft className="size-4 text-[var(--color-ink-subtle)] rtl:rotate-0 ltr:rotate-180" aria-hidden />
        <span className={cn('tabular font-bold', a.unknown < b.unknown && 'text-[var(--color-success)]')}>{formatNumber(a.unknown)}</span>
        {!preview.complete && <span className="t-caption" data-testid="run-partial">{t('dataQuality.repairs.run.partial')}</span>}
      </div>

      {preview.effect.campaigns.length > 0 && (
        <ul className="flex flex-wrap gap-1.5" data-testid="run-campaigns">
          {preview.effect.campaigns.slice(0, 6).map((k) => (
            <li key={k.name} className="max-w-56 truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem]" title={k.name}>
              {k.name} · {formatNumber(k.before)} ← {formatNumber(k.after)}
            </li>
          ))}
        </ul>
      )}

      <div className="flex flex-wrap items-center gap-2">
        {preview.can_apply && writes > 0 && !confirming && (
          <button type="button" data-testid="run-apply" onClick={() => setConfirming(true)}
            className="pressable inline-flex items-center gap-1.5 rounded-full bg-[var(--brand)] px-3 py-1.5 text-[0.875rem] font-medium text-[var(--brand-ink)]">
            <CheckCircle2 className="size-4" aria-hidden />{t('dataQuality.repairs.run.apply', { count: writes })}
          </button>
        )}
        {confirming && (
          <button type="button" data-testid="run-confirm" disabled={apply.isPending} onClick={() => apply.mutate(preview)}
            className="pressable inline-flex items-center gap-1.5 rounded-full bg-[var(--color-danger)] px-3 py-1.5 text-[0.875rem] font-medium text-white disabled:opacity-60">
            {apply.isPending ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <CheckCircle2 className="size-4" aria-hidden />}{t('dataQuality.repairs.run.confirm', { count: writes })}
          </button>
        )}
        <button type="button" data-testid="run-cancel" onClick={() => { setPreview(null); setConfirming(false) }}
          className="pressable inline-flex items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-3 py-1.5 text-[0.875rem]">
          <X className="size-4" aria-hidden />{t('dataQuality.repairs.run.cancel')}
        </button>
        {writes === 0 && <span className="t-caption" data-testid="run-nothing">{t('dataQuality.repairs.run.nothing')}</span>}
      </div>
    </div>
  )
}
