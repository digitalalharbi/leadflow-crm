import { Info } from 'lucide-react'
import { useKpis } from '@/features/kpis'

/** The definition of a figure from the server's one registry: an icon with a tooltip, never a line of text. Nothing until it loads. */
export function KpiHint({ rule, testId }: { rule: string; testId?: string }) {
  const kpis = useKpis()
  const k = kpis[rule]
  if (!k) return null

  return <Info className="size-3.5 shrink-0 text-[var(--color-ink-subtle)]" aria-label={k.formula} role="img" data-testid={testId ?? `kpi-hint-${rule}`}><title>{k.formula}</title></Info>
}

/** Where a figure's list lives, from the same registry; falls back to the page's own link until it loads. */
export function useKpiHref(rule: string, fallback: string): string {
  return useKpis()[rule]?.href ?? fallback
}
