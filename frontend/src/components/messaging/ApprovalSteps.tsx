import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Check, Clock, FileEdit, X } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input } from '@/components/ui'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { setApproval, type Approval } from '@/features/messaging'
import type { MessageTemplate } from '@/types/api'
import { cn } from '@/lib/cn'

const STYLE: Record<Approval | 'unknown', { icon: LucideIcon; tone: string }> = {
  draft: { icon: FileEdit, tone: 'var(--color-ink-subtle)' },
  pending: { icon: Clock, tone: 'var(--color-warning)' },
  approved: { icon: Check, tone: 'var(--color-success)' },
  rejected: { icon: X, tone: 'var(--color-danger)' },
  unknown: { icon: Clock, tone: 'var(--color-ink-subtle)' },
}

/** The next move for each state, as named steps: the person records what Meta answered. */
const NEXT: Record<Approval | 'unknown', Approval[]> = {
  draft: ['pending'],
  pending: ['approved', 'rejected'],
  approved: [],
  rejected: ['draft'],
  unknown: ['approved', 'pending'],
}

/**
 * Where Meta's approval of a WhatsApp message stands, and the one or two steps that move it on. Only an approved
 * message can open a conversation outside the 24-hour window, so the state is on the row, not in a settings page.
 */
export function ApprovalSteps({ template }: { template: MessageTemplate }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [refusing, setRefusing] = useState(false)
  const [reason, setReason] = useState('')

  const status: Approval | 'unknown' = template.approval_status ?? 'unknown'
  const { icon: Icon, tone } = STYLE[status]

  const move = useMutation({
    mutationFn: ({ to, why }: { to: Approval; why?: string }) => setApproval(template.id, to, why),
    onSuccess: () => {
      setRefusing(false)
      setReason('')
      void queryClient.invalidateQueries({ queryKey: ['message-templates'] })
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  return (
    <span className="flex flex-wrap items-center gap-1.5" data-testid="approval-steps">
      <span
        className="inline-flex max-w-full items-center gap-1 rounded-full px-2.5 py-1 text-[0.8125rem] font-semibold"
        style={{ color: `color-mix(in srgb, ${tone} 85%, var(--color-ink))`, background: `color-mix(in srgb, ${tone} 13%, transparent)` }}
        title={template.approval_reason ?? t(`messaging.approval.${status}Tip`)}
        data-testid={`approval-${status}`}
      >
        <Icon className="size-3.5 shrink-0" aria-hidden />
        <span className="truncate">{t(`messaging.approval.${status}`)}</span>
      </span>

      {template.approval_status === 'rejected' && template.approval_reason && (
        <span className="max-w-[16rem] truncate text-[0.8125rem] text-[var(--color-danger)]" title={template.approval_reason}>{template.approval_reason}</span>
      )}

      {refusing ? (
        <span className="flex items-center gap-1.5">
          <Input aria-label={t('messaging.approval.why')} placeholder={t('messaging.approval.why')} value={reason} onChange={(e) => setReason(e.target.value)} className="h-8 w-44" data-testid="approval-reason" />
          <Button size="sm" disabled={!reason.trim()} loading={move.isPending} onClick={() => move.mutate({ to: 'rejected', why: reason })}>{t('common.save')}</Button>
          <Button size="sm" variant="ghost" onClick={() => setRefusing(false)}>{t('common.cancel')}</Button>
        </span>
      ) : (
        NEXT[status].map((to) => (
          <Button
            key={to}
            size="sm"
            variant="outline"
            className={cn('h-8')}
            loading={move.isPending && move.variables?.to === to}
            onClick={() => (to === 'rejected' ? setRefusing(true) : move.mutate({ to }))}
            data-testid={`approval-to-${to}`}
          >
            {t(`messaging.approval.to.${to}`)}
          </Button>
        ))
      )}
    </span>
  )
}
