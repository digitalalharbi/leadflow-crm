import { useQuery } from '@tanstack/react-query'
import { Clock, Filter, Sparkles, Trophy, TrendingDown, TrendingUp } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { Hint } from '@/components/boards'
import { cn } from '@/lib/cn'

interface Insight {
  key: string
  tone: 'good' | 'warn' | 'neutral'
  values: Record<string, string | number>
}

const ICON: Record<string, LucideIcon> = {
  leads_up: TrendingUp,
  leads_down: TrendingDown,
  leads_steady: Sparkles,
  leads_this_month: Sparkles,
  best_source: Trophy,
  response_slow: Clock,
  response_fast: Clock,
  biggest_leak: Filter,
}

/** The one figure each finding is about, and how it is written. The full sentence stays one hover away. */
const HEADLINE: Record<string, (v: Insight['values']) => string> = {
  leads_up: (v) => `+${v.change}%`,
  leads_down: (v) => `\u2212${v.change}%`,
  leads_steady: (v) => `${v.count}`,
  leads_this_month: (v) => `${v.count}`,
  best_source: (v) => `${v.best_rate}%`,
  response_slow: (v) => `${v.slow_share}%`,
  response_fast: (v) => `${v.median}`,
  biggest_leak: (v) => `\u2212${v.lost}%`,
}

const TONE: Record<Insight['tone'], string> = {
  good: 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]',
  warn: 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--status-warn-ink,var(--color-warning))]',
  neutral: 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
}

/**
 * What to read first, as a row of small tiles: an icon, the short name of the finding and its one
 * figure. The sentence it comes from, with every number it is made of, is the tooltip. When there is
 * nothing to say (too few leads, nothing that moved) there is no strip at all.
 */
export function InsightStrip() {
  const { t } = useTranslation()
  const { data } = useQuery({
    queryKey: ['report-insights'],
    queryFn: () => apiGet<{ insights: Insight[] }>('/reports/insights'),
    staleTime: 5 * 60_000,
  })

  const insights = data?.insights ?? []

  if (insights.length === 0) return null

  return (
    <section className="mb-3 grid grid-cols-[repeat(auto-fit,minmax(11rem,1fr))] gap-2" aria-label={t('reports.insights.title')} data-testid="insight-strip">
      {insights.map((insight) => {
        const Icon = ICON[insight.key] ?? Sparkles

        // Platform and stage are keys on the wire and words on the screen.
        const values = {
          ...insight.values,
          best: insight.values.best ? t(`platforms.${insight.values.best}`, { defaultValue: String(insight.values.best) }) : undefined,
          worst: insight.values.worst ? t(`platforms.${insight.values.worst}`, { defaultValue: String(insight.values.worst) }) : undefined,
          from: insight.values.from ? t(`status.${insight.values.from}`) : undefined,
          to: insight.values.to ? t(`status.${insight.values.to}`) : undefined,
        }
        const headline = (HEADLINE[insight.key] ?? (() => ''))(insight.values)
        const sentence = t(`reports.insights.${insight.key}`, values)

        return (
          <article key={insight.key} data-testid={`insight-${insight.key}`} className="flex min-w-0 items-center gap-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] px-3 py-2 shadow-[var(--shadow-card)]">
            <span className={cn('grid size-8 shrink-0 place-items-center rounded-full', TONE[insight.tone])} aria-hidden><Icon className="size-4" /></span>
            <p className="flex min-w-0 flex-1 items-baseline justify-between gap-2" title={sentence}>
              <span className="truncate text-[0.875rem] text-[var(--color-ink-muted)]">{t(`reports.insights.short.${insight.key}`)}</span>
              <span className="shrink-0 text-[1.0625rem] font-bold tabular-nums" dir="ltr">{headline}</span>
            </p>
            <Hint text={sentence} />
          </article>
        )
      })}
    </section>
  )
}
