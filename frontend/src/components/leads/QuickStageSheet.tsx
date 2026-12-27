import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Button, Input, Modal } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { changeLeadStatus, fetchLostReasons } from '@/features/leads'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import type { LeadStatus } from '@/types/api'

/** The path a rep moves a lead along from the list; the odd ends (invalid, no response) stay on the lead screen. */
const STAGES: LeadStatus[] = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won', 'lost']

/** The stages where a manager asks why: the opportunity, the appointment, the negotiation and the sale. */
export const DECISION_STAGES: LeadStatus[] = ['qualified', 'appointment', 'negotiation', 'won']

/** Ready reasons as chips plus one short optional note: the same control on the phone sheet and the desktop lead screen. */
export function DecisionWhy({ stage, why, note, onWhy, onNote }: { stage: LeadStatus; why: string; note: string; onWhy: (v: string) => void; onNote: (v: string) => void }) {
  const { t } = useTranslation()
  const options = [0, 1].map((i) => t(`leadsHub.whyChips.${stage}_${i}`))
  return (
    <div className="space-y-2" data-testid="quick-why">
      <OptionChips label={t('leadsHub.why')} testId="quick-why-chips" value={why} onChange={(key) => onWhy(why === key ? '' : key)} options={options.map((label) => ({ key: label, label }))} />
      <Input value={note} maxLength={120} onChange={(e) => onNote(e.target.value)} placeholder={t('leadsHub.whyHint')} aria-label={t('leadsHub.why')} data-testid="quick-why-note" />
    </div>
  )
}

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
  // Why a stage moved: one tap on a ready reason and/or a few words; both optional, and nothing here blocks the move.
  const [why, setWhy] = useState('')
  const [note, setNote] = useState('')

  useEffect(() => {
    if (open) {
      setStage(current)
      setReason('')
      setWhy('')
      setNote('')
    }
  }, [open, current])

  const { data: reasons = [] } = useQuery({ queryKey: ['lost-reasons'], queryFn: fetchLostReasons, enabled: open && stage === 'lost' })

  const move = useMutation({
    mutationFn: () => changeLeadStatus(leadId, stage, stage === 'lost' ? { lost_reason_id: reason } : decision ? { decision_reason: decision } : undefined),
    onSuccess: () => {
      toast(`${t('leadsHub.stage.moved')} ${t(`status.${stage}`)}`, 'success')
      for (const key of ['leads', 'lead-segments', 'dashboard', 'follow-up-counts']) void queryClient.invalidateQueries({ queryKey: [key] })
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const asks = DECISION_STAGES.includes(stage)
  const decision = asks ? [why, note.trim()].filter(Boolean).join(' — ') : ''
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
          onChange={(key) => { setStage(key as LeadStatus); setReason(''); setWhy('') }}
          options={STAGES.map((key) => ({ key, label: t(`status.${key}`) }))}
        />
        {asks && (
          <DecisionWhy stage={stage} why={why} note={note} onWhy={setWhy} onNote={setNote} />
        )}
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
