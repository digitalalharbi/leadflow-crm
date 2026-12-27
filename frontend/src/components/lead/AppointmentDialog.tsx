import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { Button, Input, Modal } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { VisitConflictNotice } from '@/components/visits/VisitConflictNotice'
import { DecisionWhy } from '@/components/leads/QuickStageSheet'
import { visitConflictsOf, type VisitConflict } from '@/features/visits'

/**
 * Book a visit without leaving the lead.
 *
 * Four fields, one of them required. Saving it moves the lead to the
 * appointment stage on the server — the rep is not asked to record the meeting
 * and then separately drag a card — and the dialog says so by closing on a
 * toast rather than by explaining.
 */
export function AppointmentDialog({
  leadId,
  open,
  onClose,
  onBooked,
}: {
  leadId: string
  open: boolean
  onClose: () => void
  onBooked: () => void
}) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [at, setAt] = useState('')
  const [minutes, setMinutes] = useState('60')
  const [location, setLocation] = useState('')
  const [why, setWhy] = useState('')
  const [whyNote, setWhyNote] = useState('')
  const [conflicts, setConflicts] = useState<VisitConflict[] | null>(null)

  const book = useMutation({
    mutationFn: (override: boolean = false) =>
      apiPost('/appointments', {
        lead_id: leadId,
        scheduled_at: new Date(at).toISOString(),
        duration_minutes: Number(minutes),
        location: location || undefined,
        override_conflicts: override || undefined,
        decision_reason: [why, whyNote.trim()].filter(Boolean).join(' — ') || undefined,
      }),
    onSuccess: () => {
      toast(t('leadView.booked'), 'success')
      setAt('')
      setLocation('')
      setWhy('')
      setWhyNote('')
      setConflicts(null)
      onBooked()
      onClose()
    },
    onError: (caught) => {
      const found = visitConflictsOf(caught)
      if (found) setConflicts(found)
      else toast(translateError(caught), 'error')
    },
  })

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={t('leadView.bookTitle')}
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button>
          <Button disabled={!at} loading={book.isPending} onClick={() => book.mutate(false)} data-testid="confirm-appointment">
            {t('leadView.book')}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Input
          label={t('leadView.when')}
          type="datetime-local"
          dir="ltr"
          value={at}
          onChange={(e) => { setAt(e.target.value); setConflicts(null) }}
          data-testid="appointment-at"
        />
        {conflicts && <VisitConflictNotice conflicts={conflicts} busy={book.isPending} onOverride={() => book.mutate(true)} />}
        <div className="min-w-0 space-y-1">
          <p className="text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">{t('leadView.duration')}</p>
          <OptionChips
            label={t('leadView.duration')}
            testId="appointment-duration"
            value={minutes}
            onChange={setMinutes}
            options={[30, 45, 60, 90, 120].map((m) => ({ key: String(m), label: t('leadView.minutes', { count: m }) }))}
          />
        </div>
        <DecisionWhy stage="appointment" why={why} note={whyNote} onWhy={setWhy} onNote={setWhyNote} />
        <Input label={t('leadView.location')} hint={t('common.optional')} value={location} onChange={(e) => setLocation(e.target.value)} />
      </div>
    </Modal>
  )
}
