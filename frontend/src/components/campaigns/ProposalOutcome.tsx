import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import type { ProposalOutcomeData } from '@/features/proposals'

type Reading = { leads: number; qualified: number } | null

function Count({ value, href, testId }: { value: number | null; href: string | null; testId: string }) {
  const text = value === null ? '—' : String(value)
  const cls = 'tabular-nums font-semibold'
  return href && value !== null
    ? <Link to={href} data-testid={testId} className={`${cls} underline-offset-2 hover:underline`}>{text}</Link>
    : <span data-testid={testId} className={cls}>{text}</span>
}

/**
 * What a carried-out proposal did, as two readings side by side: before and after, each with the customers and the
 * qualified, each number opening the list it counted. A reading not taken yet is a dash, never a zero. Two readings,
 * not a cause: nothing here says the proposal made the difference.
 */
export function ProposalOutcome({ outcome }: { outcome: ProposalOutcomeData | null | undefined }) {
  const { t } = useTranslation()

  if (!outcome) return null

  const cell = (label: string, r: Reading, h: { leads: string | null; qualified: string | null }, key: string) => (
    <div className="flex min-w-0 flex-1 basis-0 flex-col gap-0.5 rounded-lg bg-black/5 px-2 py-1 dark:bg-white/10" data-testid={`proposal-outcome-${key}`}>
      <span className="truncate text-[11px] opacity-60">{label}</span>
      <span className="flex flex-wrap items-baseline gap-x-2 text-xs">
        <span className="whitespace-nowrap"><Count value={r?.leads ?? null} href={h.leads} testId={`proposal-outcome-${key}-leads`} /> <span className="opacity-60">{t('proposalOutcome.leads')}</span></span>
        <span className="whitespace-nowrap"><Count value={r?.qualified ?? null} href={h.qualified} testId={`proposal-outcome-${key}-qualified`} /> <span className="opacity-60">{t('proposalOutcome.qualified')}</span></span>
      </span>
    </div>
  )

  return (
    <div data-testid="proposal-outcome" data-state={outcome.state} className="flex min-w-0 flex-wrap items-stretch gap-2">
      {cell(t('proposalOutcome.before'), outcome.before, { leads: outcome.links.before_leads, qualified: outcome.links.before_qualified }, 'before')}
      {cell(t('proposalOutcome.after'), outcome.after, { leads: outcome.links.after_leads, qualified: outcome.links.after_qualified }, 'after')}
      {outcome.state === 'waiting' && <span data-testid="proposal-outcome-waiting" className="w-full text-[11px] opacity-60">{t('proposalOutcome.waiting', { count: outcome.window_days })}</span>}
    </div>
  )
}
