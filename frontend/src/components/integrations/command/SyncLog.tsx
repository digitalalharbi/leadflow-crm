import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { CheckCircle2, XCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards/FilterChips'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { SyncHealthBoard } from '@/components/integrations/SyncHealthBoard'
import { Drawer, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { CATEGORY_COLOR, categoryOfText, type FailureCategory } from '@/features/integrationCommand'
import { apiGet, http } from '@/lib/api'
import { formatLastSeen, formatNumber } from '@/lib/format'

interface Run { id: number; provider: string | null; name: string | null; created: number; duplicates: number; failed: number; error: string | null; ran_at: string }
interface Hook { id: string; provider: string; status: string; error: string | null; received_at: string }
interface Attempt { key: string; provider: string; at: string; ok: boolean; created: number | null; duplicates: number | null; failed: number | null; category: FailureCategory | null; reason: string | null; kind: 'pull' | 'webhook' }

/**
 * Every attempt, newest first, in a panel beside the page that stays shut until asked for: when it ran, which channel, how many events it
 * brought (new, duplicate, failed) and, when it failed, the category and the provider's own words. Pulls and arrivals are one list; the
 * chips filter by channel and by category. The per-source health (lag, last good read, catch-up) sits under it.
 */
export function SyncLog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const [channel, setChannel] = useState('')
  const [category, setCategory] = useState('')

  const runs = useQuery({ queryKey: ['sync-runs'], queryFn: () => apiGet<{ runs: Run[] }>('/integrations/sync-runs'), enabled: open })
  const hooks = useQuery({
    queryKey: ['webhook-logs', 'attempts'],
    queryFn: () => http.get('/webhook-logs', { params: { per_page: 30 } }).then((r) => r.data.data as Hook[]),
    enabled: open,
  })

  const attempts = useMemo<Attempt[]>(() => {
    const pulls: Attempt[] = (runs.data?.runs ?? []).map((r) => ({
      key: `run-${r.id}`, provider: r.provider ?? r.name ?? '', at: r.ran_at, ok: !r.error && r.failed === 0, created: r.created, duplicates: r.duplicates, failed: r.failed,
      category: r.error ? categoryOfText(r.error) : r.failed > 0 ? 'data' : null, reason: r.error, kind: 'pull',
    }))
    const arrivals: Attempt[] = (hooks.data ?? []).map((h) => ({
      key: `hook-${h.id}`, provider: h.provider, at: h.received_at, ok: h.status === 'accepted' || h.status === 'duplicate', created: h.status === 'accepted' ? 1 : 0, duplicates: h.status === 'duplicate' ? 1 : 0,
      failed: h.status === 'accepted' || h.status === 'duplicate' ? 0 : 1, category: h.error ? categoryOfText(h.error) : h.status === 'accepted' || h.status === 'duplicate' ? null : 'unknown', reason: h.error, kind: 'webhook',
    }))

    return [...pulls, ...arrivals].toSorted((a, b) => b.at.localeCompare(a.at)).slice(0, 80)
  }, [runs.data, hooks.data])

  const providers = Array.from(new Set(attempts.map((a) => a.provider).filter(Boolean)))
  const categories = Array.from(new Set(attempts.map((a) => a.category).filter((c): c is FailureCategory => c !== null)))
  const visible = attempts.filter((a) => (channel === '' || a.provider === channel) && (category === '' || a.category === category))
  const loading = runs.isLoading || hooks.isLoading

  return (
    <Drawer open={open} onClose={onClose} title={t('icmd.log.title')} size="lg" testId="sync-log">
      <div className="space-y-3">
        <FilterChips label={t('icmd.channel')} allLabel={t('common.all')} value={channel} onChange={setChannel} testId="log-channel"
          options={providers.map((p) => ({ key: p, label: t(`health.name.${p}`, { defaultValue: p }) }))} />
        <FilterChips label={t('icmd.reason')} allLabel={t('common.all')} value={category} onChange={setCategory} testId="log-category"
          options={categories.map((c) => ({ key: c, label: t(`icmd.cat.${c}`), color: CATEGORY_COLOR[c] }))} />

        {runs.isError && hooks.isError ? <ErrorState message={t('automation.slow')} onRetry={() => { void runs.refetch(); void hooks.refetch() }} />
          : loading ? <Skeleton className="h-40" />
            : visible.length === 0 ? <EmptyState title={t('icmd.log.none')} />
              : (
                <ol className="space-y-1" data-testid="log-list">
                  {visible.map((a) => (
                    <li key={a.key} className="flex min-w-0 items-center gap-2 rounded-xl border border-[var(--color-line)] bg-[var(--color-surface)] p-2" data-ok={a.ok ? 'yes' : 'no'} data-kind={a.kind}>
                      <ProviderMark provider={a.provider} size="sm" />
                      <div className="min-w-0 flex-1">
                        <p className="flex min-w-0 items-center gap-1.5 text-[0.9375rem] font-semibold">
                          {a.ok ? <CheckCircle2 className="size-4 shrink-0 text-[var(--color-success)]" aria-hidden /> : <XCircle className="size-4 shrink-0 text-[var(--color-danger)]" aria-hidden />}
                          <span className="truncate">{t(`health.name.${a.provider}`, { defaultValue: a.provider })}</span>
                          <span className="t-caption hidden shrink-0 min-[420px]:inline">{t(`icmd.log.kind.${a.kind}`)}</span>
                        </p>
                        {a.reason ? <p className="truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={a.reason}>{a.category ? `${t(`icmd.cat.${a.category}`)} — ` : ''}{a.reason}</p> : null}
                      </div>
                      <dl className="flex shrink-0 gap-2 text-center text-[0.8125rem] tabular-nums" dir="ltr">
                        {([['created', a.created], ['duplicates', a.duplicates], ['failed', a.failed]] as const).map(([k, v]) => (
                          <div key={k} title={t(`icmd.log.count.${k}`)}><dd className={k === 'failed' && (v ?? 0) > 0 ? 'font-bold text-[var(--color-danger)]' : 'font-semibold'}>{v === null ? '—' : formatNumber(v, i18n.language)}</dd></div>
                        ))}
                      </dl>
                      <span className="t-caption w-16 shrink-0 text-end tabular-nums">{formatLastSeen(a.at, i18n.language)}</span>
                    </li>
                  ))}
                </ol>
              )}

        <SyncHealthBoard />
      </div>
    </Drawer>
  )
}
