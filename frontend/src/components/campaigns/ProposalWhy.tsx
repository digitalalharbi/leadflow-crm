import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import type { ProposalWhyData } from '@/features/proposals'

const TONE = { high: 'bg-emerald-500', medium: 'bg-amber-500', low: 'bg-rose-500' } as const
const FILL = { high: 3, medium: 2, low: 1 } as const

/**
 * Why a proposal was made, in three marks: the reason, the evidence (whole counts from this workspace, the count
 * opening the very list it counts) and how sure it is (three bars from the sample). No text block, no choice to make.
 */
export function ProposalWhy({ why }: { why: ProposalWhyData }) {
  const { t } = useTranslation()
  const level = why.confidence

  return (
    <div data-testid="proposal-why" data-confidence={level} className="flex flex-wrap items-center gap-2 text-xs">
      <span className="truncate font-medium" dir="auto" title={why.reason} data-testid="proposal-why-reason">{why.reason}</span>
      {why.link ? (
        <Link to={why.link} data-testid="proposal-why-leads" className="rounded-full bg-black/5 px-2 py-0.5 dark:bg-white/10" aria-label={t('proposalWhy.open')}>
          {t('proposalWhy.leads', { count: why.evidence.leads })}
        </Link>
      ) : (
        <span data-testid="proposal-why-leads" className="rounded-full bg-black/5 px-2 py-0.5 dark:bg-white/10">{t('proposalWhy.leads', { count: why.evidence.leads })}</span>
      )}
      <span data-testid="proposal-why-qualified" className="rounded-full bg-black/5 px-2 py-0.5 dark:bg-white/10">{t('proposalWhy.qualified', { count: why.evidence.qualified })}</span>
      <span data-testid="proposal-why-days" className="text-[11px] opacity-60">{t('proposalWhy.days', { count: why.window_days })}</span>
      <span className="ms-auto inline-flex items-center gap-1" title={`${t('proposalWhy.confidence')}: ${t(`proposalWhy.level.${level}`)}`}>
        <span className="flex gap-0.5" aria-hidden>
          {[1, 2, 3].map((n) => <i key={n} className={`h-2 w-3 rounded-sm ${n <= FILL[level] ? TONE[level] : 'bg-black/10 dark:bg-white/10'}`} />)}
        </span>
        <span data-testid="proposal-why-level">{t(`proposalWhy.level.${level}`)}</span>
      </span>
    </div>
  )
}
