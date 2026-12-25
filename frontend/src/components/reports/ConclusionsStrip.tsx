import { Link } from 'react-router-dom'
import { Lightbulb } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useReportBoards, type BoardFilters } from '@/features/reportBoards'
import { findingText } from '@/lib/findings'
import { Hint } from '@/components/boards'
import { cn } from '@/lib/cn'
import type { Finding } from '@/features/reportShares'

const TONE: Record<string, string> = {
  critical: 'bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] text-[var(--color-danger)]',
  warning: 'bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)]',
}

/**
 * Conclusions and decisions above every report tab: what the server found for the period and filters on screen, and
 * what to do about it. The wording comes from the findings catalogue; nothing here is computed in the browser. With
 * no finding the strip says so with a dash, never an invented sentence.
 */
export function ConclusionsStrip({ filters, enabled = true }: { filters: BoardFilters; enabled?: boolean }) {
  const { t } = useTranslation()
  const q = useReportBoards(['insights', 'recommendations'], filters, enabled)

  if (!enabled || q.isLoading) return null
  if (q.isError || (q.data?.withheld?.length ?? 0) === 2) return null

  const insights = q.data?.insights ?? []
  const actions = q.data?.recommendations ?? []
  const items: { f: Finding; kind: 'insight' | 'action' }[] = [
    ...insights.slice(0, 2).map((f) => ({ f, kind: 'insight' as const })),
    ...actions.slice(0, 2).map((f) => ({ f, kind: 'action' as const })),
  ]

  return (
    <div className="flex min-w-0 flex-wrap items-center gap-1.5 border-b border-[var(--color-line)] px-3 py-2" data-testid="report-conclusions">
      <span className="inline-flex shrink-0 items-center gap-1 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]">
        <Lightbulb className="size-4" aria-hidden />{t('reports.conclusions')}<Hint text={t('reports.conclusionsHint')} />
      </span>
      {items.length === 0 && <span className="text-[var(--color-ink-subtle)]" data-testid="report-conclusions-empty">—</span>}
      {items.map(({ f, kind }, i) => {
        const text = findingText(t, kind === 'action' ? 'action' : 'finding', f)
        if (!text) return null
        const cls = cn('min-w-0 max-w-full truncate rounded-full px-2.5 py-1 text-[0.8125rem] font-medium', TONE[f.severity ?? 'info'] ?? 'bg-[var(--color-chrome-fill)]')

        return f.link && kind === 'action'
          ? <Link key={i} to={f.link} title={text} className={cn(cls, 'pressable')} data-testid="report-conclusion">{text}</Link>
          : <span key={i} title={text} className={cls} data-testid="report-conclusion">{text}</span>
      })}
    </div>
  )
}
