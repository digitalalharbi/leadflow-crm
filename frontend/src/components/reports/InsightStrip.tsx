import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { MetricStrip, type MetricItem } from '@/components/ui/MetricStrip'

interface Insight {
  key: string
  tone: 'good' | 'warn' | 'neutral'
  values: Record<string, string | number>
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
  biggest_leak: (v) => `${v.lost}%`,
}

const TONE = { good: 'good', warn: 'warn', neutral: 'neutral' } as const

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

  const items: MetricItem[] = insights.map((insight) => {
    // Platform and stage are keys on the wire and words on the screen.
    const values = {
      ...insight.values,
      best: insight.values.best ? t(`platforms.${insight.values.best}`, { defaultValue: String(insight.values.best) }) : undefined,
      worst: insight.values.worst ? t(`platforms.${insight.values.worst}`, { defaultValue: String(insight.values.worst) }) : undefined,
      from: insight.values.from ? t(`status.${insight.values.from}`) : undefined,
      to: insight.values.to ? t(`status.${insight.values.to}`) : undefined,
    }

    return {
      key: insight.key,
      label: t(`reports.insights.short.${insight.key}`),
      value: (HEADLINE[insight.key] ?? (() => ''))(insight.values),
      tone: TONE[insight.tone] === 'good' ? 'good' : TONE[insight.tone] === 'warn' ? 'warn' : 'neutral',
      hint: t(`reports.insights.${insight.key}`, values),
    }
  })

  return <MetricStrip items={items} testId="insight-strip" className="mb-3" />
}
