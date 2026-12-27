import { useTranslation } from 'react-i18next'
import type { LeadActivity } from '@/types/api'

/**
 * Why this person has the lead, in one short sentence for a manager or the owner: the narrowing rules that applied and how
 * the last choice was made among who was left. Read from the assignment record already on the lead; absent for a lead
 * somebody was given by hand (there is no distribution decision to explain).
 */
interface Why { rules?: string[]; strategy?: string | null; availability?: boolean }

export function AssignmentWhy({ activities, owner }: { activities: LeadActivity[]; owner: string | null | undefined }) {
  const { t } = useTranslation()
  const last = [...activities].filter((a) => a.type === 'assigned' && (a.meta as { why?: Why } | null)?.why).sort((x, y) => y.created_at.localeCompare(x.created_at))[0]
  const why = (last?.meta as { why?: Why } | null)?.why

  if (!why || !owner) return null

  const parts = [
    ...(why.rules ?? []).map((r) => t(`work.assignment.rule.${r}`, { defaultValue: r })),
    ...(why.strategy ? [t(`work.assignment.strategy.${why.strategy}`)] : []),
  ]

  return (
    <p className="t-caption rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2" data-testid="assignment-why">
      {t('leadAssignment.sentence', { name: owner, why: parts.join(' · ') })}
      {why.availability && <> · {t('work.assignment.away')}</>}
    </p>
  )
}
