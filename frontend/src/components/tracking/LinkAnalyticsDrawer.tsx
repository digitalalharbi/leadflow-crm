import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { FunnelBoard, Hint, OptionChips, TrendsBoard, type TrendRow } from '@/components/boards'
import { Drawer, ErrorState, MetricPill, Skeleton } from '@/components/ui'
import { AreaTrend } from '@/components/visual'
import { fetchLinkAnalytics } from '@/features/hub'
import { formatMoneyCompact, formatNumber, formatRelative } from '@/lib/format'
import { funnelStages, leadRate } from '@/lib/linkCentre'
import { leadsHref } from '@/lib/linkLists'
import { HealthBadge, HealthChecks } from './HealthChecks'

/**
 * One link, from the first tap to the riyal, as the same boards the centre uses: the funnel with its biggest leak, this
 * period against the one before, the daily trend, whether the tracking can be trusted, and what has just happened as a
 * timeline. Money appears only for those who may see money; an absent figure is a dash.
 */
export function LinkAnalyticsDrawer({ linkId, onClose }: { linkId: string | null; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const [days, setDays] = useState(30)
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['link-analytics', linkId, days], queryFn: () => fetchLinkAnalytics(linkId!, days), enabled: linkId !== null })
  const a = data?.analytics
  const n = (v: number | null | undefined) => formatNumber(v ?? 0, i18n.language)
  const prev = data?.previous
  const scope = data && linkId ? { linkId, range: data.range } : null
  const open = (key: string) => (scope ? leadsHref(scope, key) : null)
  const verdictsKnown = a ? (['accepted_new', 'accepted_returning', 'duplicate_replays', 'rejected'] as const).some((k) => (a.counts[k] ?? 0) > 0) : false

  const rows: TrendRow[] = a ? [
    { key: 'clicks', label: t('tracking.stat.clicks'), current: a.counts.clicks, previous: prev?.clicks, format: n },
    { key: 'visitors', label: t('hub.analytics.count.unique_visitors'), current: a.counts.unique_visitors, previous: prev?.unique_visitors, format: n },
    { key: 'leads', label: t('tracking.stat.leads'), href: open('leads'), current: a.counts.leads, previous: prev?.leads, format: n },
    { key: 'rate', label: t('linkCentre.centre.rate'), current: leadRate(a.counts.clicks, a.counts.leads), previous: prev ? leadRate(prev.clicks, prev.leads) : null, format: (v) => `${v < 10 ? v.toFixed(1) : Math.round(v)}%` },
    { key: 'qualified', label: t('hub.analytics.count.qualified'), href: open('qualified'), current: a.counts.qualified, previous: prev?.qualified, format: n },
    { key: 'won', label: t('tracking.stat.won'), href: open('won'), current: a.counts.won, previous: prev?.won, format: n },
    ...(a.counts.revenue !== null && a.counts.revenue !== undefined ? [{ key: 'revenue', label: t('tracking.stat.revenue'), current: a.counts.revenue, previous: prev?.revenue, format: (v: number) => formatMoneyCompact(v, 'SAR', i18n.language) }] : []),
    { key: 'whatsapp', label: t('linkCentre.centre.waClicks'), current: a.counts.whatsapp, previous: prev?.whatsapp, format: n },
  ] : []

  return (
    <Drawer open={linkId !== null} onClose={onClose} title={data?.link.name ?? t('hub.analytics.title')} testId="link-analytics" size="lg">
      {isLoading ? <Skeleton className="h-64" /> : isError || !data || !a ? <ErrorState onRetry={() => void refetch()} /> : (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <HealthBadge status={data.health.status} testId="analytics-health" />
            <OptionChips label={t('common.date')} testId="analytics-range" value={String(days)} onChange={(v) => setDays(Number(v))} options={[7, 30, 90].map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))} />
          </div>

          {a.stages && (
            <section className="flex flex-wrap items-center gap-1.5" data-testid="analytics-stages">
              {(['visit', 'tracked_click', 'redirect', 'filtered'] as const).map((k) => (
                <MetricPill key={k} label={t(`linkCentre.stage.${k}`)} value={n(a.stages![k])} testId={`stage-${k}`} />
              ))}
              <Hint text={t('linkCentre.method.clicks')} />
            </section>
          )}

          {/* What the server said about each press of the button — a new customer, a returning one, the same send twice, a refusal.
              An older link has no such trail: every figure is a dash, never a zero that reads as "all refused". */}
          <section className="flex flex-wrap items-center gap-1.5" data-testid="analytics-verdicts">
            {(['accepted_new', 'accepted_returning', 'duplicate_replays', 'rejected'] as const).map((k) => (
              <MetricPill key={k} label={t(`hub.analytics.verdict.${k}`)} value={verdictsKnown ? n(a.counts[k]) : '—'} testId={`verdict-${k}`} />
            ))}
            <MetricPill label={t('hub.analytics.rate.acceptance_rate')} value={a.rates.acceptance_rate === null || a.rates.acceptance_rate === undefined ? '—' : `${a.rates.acceptance_rate}%`} testId="verdict-rate" />
          </section>

          {/* A tap is not a message: the taps are what the link counted, the messages are what really arrived with evidence of this
              link. With no WhatsApp connection nothing was measured, so messages read "—" and never 0. */}
          {(a.counts.whatsapp ?? 0) > 0 || a.counts.whatsapp_messages != null ? (
            <section className="flex flex-wrap items-center gap-1.5" data-testid="analytics-whatsapp">
              <MetricPill label={t('hub.analytics.wa.taps')} value={n(a.counts.whatsapp)} testId="wa-taps" />
              <MetricPill label={t('hub.analytics.wa.messages')} value={a.counts.whatsapp_messages == null ? '—' : n(a.counts.whatsapp_messages)} testId="wa-messages" />
              <MetricPill label={t('hub.analytics.wa.conversations')} value={a.counts.whatsapp_conversations == null ? '—' : n(a.counts.whatsapp_conversations)} testId="wa-conversations" />
            </section>
          ) : null}

          <section data-testid="analytics-funnel">
            <FunnelBoard stages={funnelStages(a.funnel).map((r) => ({ key: r.key, label: t(`hub.funnel.step.${r.key}`), count: r.count, href: open(r.key) ?? undefined }))} />
          </section>

          <section data-testid="analytics-trends">
            <TrendsBoard rows={rows} currentLabel={t('dashboard.lastDays', { count: days })} previousLabel={t('linkCentre.centre.before')} />
          </section>

          <section>
            <AreaTrend points={a.trend.map((d) => ({ label: d.date, value: d.clicks }))} valueLabel={t('hub.analytics.count.clicks')} testId="analytics-trend" />
          </section>

          <section>
            <h3 className="mb-2 font-extrabold">{t('hub.health.title')}</h3>
            <HealthChecks checks={data.health.checks} />
          </section>

          <section data-testid="analytics-timeline">
            <h3 className="mb-2 font-extrabold">{t('hub.analytics.recent')}</h3>
            {data.recent.length === 0 ? <p className="t-caption text-[var(--color-ink-subtle)]">—</p> : (
              <ol className="relative space-y-2 border-s border-[var(--color-line)] ps-3" data-testid="analytics-recent">
                {data.recent.map((e, i) => (
                  <li key={i} className="flex items-center justify-between gap-2 text-[0.9375rem]">
                    <span className="absolute -ms-[1.125rem] size-2 rounded-full bg-[var(--brand)]" aria-hidden />
                    <span dir="ltr" className="truncate font-mono text-[0.875rem]">{e.event}</span>
                    <span className="shrink-0 text-[var(--color-ink-subtle)]">{formatRelative(e.at, i18n.language)}</span>
                  </li>
                ))}
              </ol>
            )}
          </section>
        </div>
      )}
    </Drawer>
  )
}
