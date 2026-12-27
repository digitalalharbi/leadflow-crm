import { ArrowRight, Ban, CircleAlert, CircleCheck, CircleDashed, Clock, type LucideIcon } from 'lucide-react'
import { Link, Navigate, useParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { ErrorState, MetricStrip, PageHeader, Skeleton, StatusMark } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { isNonAdSource, sourceList, useNonAdSources, type NonAdSource } from '@/features/nonAdSources'
import { formatNumber, formatRelative } from '@/lib/format'

const STATE: Record<NonAdSource['state'], { tone: Tone; icon: LucideIcon }> = {
  ok: { tone: 'good', icon: CircleCheck },
  quiet: { tone: 'warn', icon: Clock },
  failing: { tone: 'bad', icon: CircleAlert },
  never: { tone: 'neutral', icon: CircleDashed },
}

/**
 * One source that needs no platform's keys, on a page of its own: the unified status word, the last thing that got in, the last thing
 * refused and why, and three numbers that each open a list of exactly that length. No sentence: the words are tooltips.
 */
export default function SourcePage() {
  const { key = '' } = useParams()
  const { t, i18n } = useTranslation()
  const sources = useNonAdSources()

  if (!isNonAdSource(key)) return <Navigate to="/integrations" replace />

  const source = sources.data?.find((s) => s.key === key)
  const days = source?.period_days ?? 30
  const state = source ? STATE[source.state] : STATE.never

  return (
    <>
      <PageHeader
        title={t(`nsrc.name.${key}`)}
        actions={<Link to="/integrations" className="pressable inline-flex min-h-9 items-center gap-1 text-[0.875rem] font-semibold text-[var(--brand)]" data-testid="source-back"><ArrowRight className="size-4 rtl:rotate-0 ltr:rotate-180" aria-hidden />{t('nsrc.back')}</Link>}
      />
      {sources.isError ? (
        <ErrorState className="py-10" message={t('nsrc.error')} onRetry={() => void sources.refetch()} />
      ) : !source ? (
        <div className="space-y-2"><Skeleton className="h-16" /><Skeleton className="h-24" /></div>
      ) : (
        <div className="space-y-3" data-testid={`source-page-${key}`}>
          <div className="flex min-w-0 flex-wrap items-center gap-2 rounded-xl border border-[var(--color-line)] p-3">
            <StatusMark tone={state.tone} icon={state.icon} label={t(`nsrc.state.${source.state}`)} testId="source-state" />
            <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-1 text-[0.8125rem]" title={t(`capabilities.status.${source.status}`)} data-testid="source-status-word">{t(`capabilities.status.${source.status}`)}</span>
            <span className="inline-flex min-w-0 items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-1 text-[0.8125rem] tabular-nums" title={t('nsrc.lastOk')} data-testid="source-last-ok">
              <CircleCheck className="size-3.5 shrink-0" aria-hidden />
              <span className="truncate">{source.last_success_at ? formatRelative(source.last_success_at, i18n.language) : t('nsrc.never')}</span>
            </span>
            {source.last_error && (
              <span className="inline-flex min-w-0 max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-1 text-[0.8125rem] text-[var(--color-danger)]" title={`${t('nsrc.lastError')}: ${source.last_error.reason}`} data-testid="source-last-error">
                <Ban className="size-3.5 shrink-0" aria-hidden />
                <span className="truncate">{t(`nsrc.reason.${source.last_error.reason}`, { defaultValue: source.last_error.reason })}</span>
                <span className="shrink-0 tabular-nums text-[var(--color-ink-muted)]">{formatRelative(source.last_error.at, i18n.language)}</span>
              </span>
            )}
          </div>
          <MetricStrip testId="source-numbers" items={[
            { key: 'received', label: t('nsrc.received', { n: days }), value: formatNumber(source.received, i18n.language), tone: source.received > 0 ? 'good' : 'neutral', hint: t('nsrc.receivedTip'), href: source.received > 0 ? sourceList(key, 'received', days) : undefined, testId: 'source-received' },
            { key: 'returning', label: t('nsrc.returning'), value: formatNumber(source.returning, i18n.language), hint: t('nsrc.returningTip'), href: source.returning > 0 ? sourceList(key, 'duplicates', days) : undefined, testId: 'source-returning' },
            { key: 'unique', label: t('nsrc.unique'), value: formatNumber(source.unique, i18n.language), tone: source.unique > 0 ? 'good' : 'neutral', hint: t('nsrc.uniqueTip'), href: source.unique > 0 ? sourceList(key, 'all', days) : undefined, testId: 'source-unique' },
          ]} />
        </div>
      )}
    </>
  )
}
