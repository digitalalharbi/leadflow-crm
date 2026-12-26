import { Info } from 'lucide-react'
import { useTranslation } from 'react-i18next'

interface Step { key: string; definition?: string }

/** What each step counts, from the report's own payload (a link has no session to read the KPI registry with): an icon with a tooltip. */
export function FunnelDefinitions({ steps }: { steps: Step[] }) {
  const { t } = useTranslation()
  const lines = steps.filter((s) => s.definition).map((s) => `${t(`revenue.step.${s.key}`, { defaultValue: t(`status.${s.key}`) })}: ${s.definition}`)
  if (lines.length === 0) return null

  return <Info className="size-3.5 shrink-0 text-[var(--color-ink-subtle)]" role="img" aria-label={lines.join('\n')} data-testid="funnel-definitions"><title>{lines.join('\n')}</title></Info>
}
