import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Button, Modal } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { changeLeadStatus, fetchLostReasons } from '@/features/leads'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import type { LeadStatus } from '@/types/api'

/** The path a rep moves a lead along from the list; the odd ends (invalid, no response) stay on the lead screen. */
const STAGES: LeadStatus[] = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won', 'lost']

/**
 * Move a lead to another stage without opening it. Stages are chips; choosing Lost asks for the reason — the same
 * rule the lead screen and the pipeline keep — and confirming is disabled until one is picked.
 */
export function QuickStageSheet({ leadId, name, current, open, onClose }: {
  leadId: string
  name: string
  current: LeadStatus
  open: boolean
  onClose: () => void
}) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [stage, setStage] = useState<LeadStatus>(current)
  const [reason, setReason] = useState('')

  useEffect(() => {
    if (open) {
      setStage(current)
      setReason('')
    }
  }, [open, current])

  const { data: reasons = [] } = useQuery({ queryKey: ['lost-reasons'], queryFn: fetchLostReasons, enabled: open && stage === 'lost' })

  const move = useMutation({
    mutationFn: () => changeLeadStatus(leadId, stage, stage === 'lost' ? { lost_reason_id: reason } : undefined),
    onSuccess: () => {
      toast(`${t('leadsHub.stage.moved')} ${t(`status.${stage}`)}`, 'success')
      for (const key of ['leads', 'lead-segments', 'dashboard', 'follow-up-counts']) void queryClient.invalidateQueries({ queryKey: [key] })
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const ready = stage !== current && (stage !== 'lost' || reason !== '')

  return (
    <Modal
      open={open}
      onClose={() => { if (!move.isPending) onClose() }}
      title={t('leadsHub.stage.title')}
      description={name}
      footer={
        <Button size="lg" className="w-full" loading={move.isPending} disabled={!ready} data-testid="stage-apply" onClick={() => move.mutate()}>
          {t('leadsHub.stage.apply')}
        </Button>
      }
    >
      <div className="space-y-3" data-testid="quick-stage-sheet">
        <OptionChips
          label={t('leadsHub.stage.title')}
          testId="quick-stage"
          value={stage}
          onChange={(key) => { setStage(key as LeadStatus); setReason('') }}
          options={STAGES.map((key) => ({ key, label: t(`status.${key}`) }))}
        />
        {stage === 'lost' && (
          <OptionChips
            label={t('leadsHub.stage.lostReason')}
            testId="quick-lost-reason"
            value={reason}
            onChange={setReason}
            options={reasons.map((r) => ({ key: String(r.id), label: r.label }))}
          />
        )}
      </div>
    </Modal>
  )
}
