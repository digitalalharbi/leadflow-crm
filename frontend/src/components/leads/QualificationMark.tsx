import { CircleCheck, CircleHelp, CircleX, PhoneOff } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { QualificationStatus } from '@/types/api'

/**
 * A small mark beside the stage: qualified, not qualified or needs review. A lead nobody has judged shows
 * nothing, so the list is not filled with "not assessed" on every row.
 */
export function QualificationMark({ status }: { status?: QualificationStatus }) {
  const { t } = useTranslation()

  if (status !== 'qualified' && status !== 'not_qualified' && status !== 'needs_review' && status !== 'unreachable') return null

  const Icon = status === 'qualified' ? CircleCheck : status === 'not_qualified' ? CircleX : status === 'unreachable' ? PhoneOff : CircleHelp
  const color = status === 'qualified' ? 'var(--color-status-won)' : status === 'not_qualified' ? 'var(--color-status-lost)' : 'var(--color-status-contacted)'

  return (
    <span title={t(`qualify.status.${status}`)} aria-label={t(`qualify.status.${status}`)} data-testid="qualification-mark" data-status={status} className="inline-grid size-5 shrink-0 place-items-center" style={{ color }}>
      <Icon className="size-4" aria-hidden />
    </span>
  )
}
