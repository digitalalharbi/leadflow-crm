import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CalendarCheck, CalendarClock, Check, Phone, UserX, X, CalendarPlus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiDownload } from '@/lib/api'
import { Badge, Button, Input, Modal } from '@/components/ui'
import { CompactRow } from '@/components/ui/CompactRow'
import { OutcomeDetails } from '@/components/work/OutcomeDetails'
import { RowShell } from '@/components/visits/RowShell'
import type { Tone } from '@/components/visual/tones'
import { moveVisit, recordVisitOutcome, visitConflictsOf, VISIT_OUTCOMES, type Visit, type VisitConflict, type VisitOutcome, type VisitStatus } from '@/features/visits'
import { VisitConflictNotice } from '@/components/visits/VisitConflictNotice'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatDateTime, formatLastSeen, telLink } from '@/lib/format'

const TONE: Record<VisitStatus, 'info' | 'success' | 'warning' | 'danger' | 'neutral'> = {
  requested: 'warning', confirmed: 'info', rescheduled: 'info', completed: 'success', no_show: 'danger', cancelled: 'neutral',
}

/**
 * One visit and every move open to it. The buttons come from the server (`moves`), so a screen
 * never offers what the workflow would refuse.
 */
export function VisitCard({ visit, className }: { visit: Visit; className?: string }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const navigate = useNavigate()

  const [timing, setTiming] = useState<'confirmed' | 'rescheduled' | null>(null)
  const [at, setAt] = useState('')
  const [resulting, setResulting] = useState(false)
  // A loss says why: pressing it opens the reasons instead of saving at once.
  const [reason, setReason] = useState('')
  const [losing, setLosing] = useState(false)
  const [conflicts, setConflicts] = useState<VisitConflict[] | null>(null)

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['visits'] })
    void queryClient.invalidateQueries({ queryKey: ['reservations'] })
    void queryClient.invalidateQueries({ queryKey: ['work-next'] })
  }

  const move = useMutation({
    mutationFn: (payload: { to: VisitStatus; scheduled_at?: string; override_conflicts?: boolean }) => moveVisit(visit.id, payload),
    onSuccess: () => { toast(t('visits.moved'), 'success'); setTiming(null); setAt(''); setConflicts(null); refresh() },
    onError: (caught) => {
      const found = visitConflictsOf(caught)
      if (found) setConflicts(found)
      else toast(translateError(caught), 'error')
    },
  })

  const result = useMutation({
    mutationFn: (outcome: VisitOutcome) => recordVisitOutcome(visit.id, outcome === 'lost' ? { outcome, lost_reason_id: reason } : { outcome }),
    onSuccess: () => { toast(t('visits.resultSaved'), 'success'); setResulting(false); setLosing(false); setReason(''); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const can = (to: VisitStatus) => visit.moves.includes(to)
  const needsResult = visit.status === 'completed' && !visit.outcome
  const when = visit.scheduled_at ? formatDateTime(visit.scheduled_at, i18n.language) : null

  const pastUnclosed = visit.is_past && ['confirmed', 'rescheduled', 'scheduled'].includes(visit.status)
  const tone: Tone = visit.status === 'no_show' || pastUnclosed ? 'bad' : visit.status === 'requested' || needsResult ? 'warn' : visit.status === 'cancelled' ? 'neutral' : 'good'
  const decision = visit.status === 'requested' ? t('visits.now.doUnanswered')
    : needsResult ? t('visits.now.doNoResult')
      : visit.status === 'no_show' ? t('visits.now.doMissed')
        : pastUnclosed ? t('visits.now.doPast')
          : visit.outcome ? t(`visits.outcome.${visit.outcome}`) : t('visits.now.ready')

  const subtitle = [when ?? t('visits.noTime', { when: formatLastSeen(visit.requested_at, i18n.language) }), visit.location, visit.project?.name, visit.property?.title].filter(Boolean).join(' · ')

  return (
    <RowShell className={className} testId={`visit-${visit.id}`} status={visit.status} tone={tone} row={(
      <CompactRow
        className="flex-wrap [&>:first-child]:min-w-40 [&>span:last-child]:min-w-0 [&>span:last-child]:max-w-full [&>span:last-child]:shrink"
        titleTestId="visit-lead"
          title={visit.lead?.full_name ?? '—'}
        subtitle={subtitle || t('visits.noUnit')}
        tone={tone}
        icon={CalendarClock}
        mark={decision}
        onOpen={visit.lead ? () => navigate(`/leads/${visit.lead?.id}`) : undefined}
        action={(
          <span className="flex flex-wrap items-center justify-end gap-1">
            <span data-testid="visit-when" className="sr-only">{when ?? t('visits.noTime', { when: formatLastSeen(visit.requested_at, i18n.language) })}</span>
            <Badge tone={TONE[visit.status]} testId="visit-status">{t(`visits.status.${visit.status}`)}</Badge>
            {visit.outcome && <Badge tone="success" testId="visit-outcome">{t(`visits.outcome.${visit.outcome}`)}</Badge>}
        <>
        {can('confirmed') && (
          <Button size="sm" icon={<CalendarCheck className="size-3.5" aria-hidden />} onClick={() => setTiming('confirmed')} data-testid="visit-confirm">{t('visits.confirm')}</Button>
        )}
        {can('rescheduled') && (
          <Button size="sm" variant="secondary" icon={<CalendarClock className="size-3.5" aria-hidden />} onClick={() => setTiming('rescheduled')} data-testid="visit-reschedule">{t('visits.reschedule')}</Button>
        )}
        {(can('completed') || needsResult) && (
          <Button size="sm" icon={<Check className="size-3.5" aria-hidden />} onClick={() => setResulting(true)} data-testid="visit-result">{needsResult ? t('visits.recordResult') : t('visits.done')}</Button>
        )}
        {can('no_show') && (
          <Button size="sm" variant="outline" icon={<UserX className="size-3.5" aria-hidden />} loading={move.isPending} onClick={() => move.mutate({ to: 'no_show' })} data-testid="visit-no-show">{t('visits.noShow')}</Button>
        )}
        {can('cancelled') && (
          <Button size="sm" variant="ghost" icon={<X className="size-3.5" aria-hidden />} loading={move.isPending} onClick={() => move.mutate({ to: 'cancelled' })} data-testid="visit-cancel">{t('visits.cancel')}</Button>
        )}
        {visit.scheduled_at && (
          <button
            type="button"
            className="t-small inline-flex items-center gap-1 px-2 py-1 hover:underline"
            data-testid="visit-ics"
            onClick={() => void apiDownload(`/appointments/${visit.id}/ics`, {}, `visit-${visit.id}.ics`)}
          >
            <CalendarPlus className="size-3.5" aria-hidden />
            {t('calendar.addToCalendar')}
          </button>
        )}
        {visit.lead?.phone && (
          <a href={telLink(visit.lead.phone) ?? '#'} className="t-small inline-flex items-center gap-1 px-2 py-1 hover:underline" dir="ltr"><Phone className="size-3.5" aria-hidden />{visit.lead.phone}</a>
        )}
        </>
          </span>
        )}
      />
      )}>
      <Modal
        open={timing !== null}
        onClose={() => setTiming(null)}
        title={timing === 'rescheduled' ? t('visits.reschedule') : t('visits.confirm')}
        size="sm"
        footer={<Button disabled={!at} loading={move.isPending} data-testid="visit-time-save" onClick={() => timing && move.mutate({ to: timing, scheduled_at: new Date(at).toISOString() })}>{t('common.save')}</Button>}
      >
        <div className="space-y-3">
          <Input type="datetime-local" label={t('leadView.when')} value={at} data-testid="visit-time" onChange={(e) => { setAt(e.target.value); setConflicts(null) }} />
          {conflicts && timing && <VisitConflictNotice conflicts={conflicts} busy={move.isPending} onOverride={() => move.mutate({ to: timing, scheduled_at: new Date(at).toISOString(), override_conflicts: true })} />}
        </div>
      </Modal>

      {/* What came of it: four big presses, never a form. */}
      <Modal open={resulting} onClose={() => { setResulting(false); setLosing(false); setReason('') }} title={t('visits.resultTitle')} size="sm">
        <div className="grid grid-cols-2 gap-2" data-testid="visit-outcomes">
          {VISIT_OUTCOMES.map((outcome) => (
            <Button key={outcome} variant={outcome === 'reservation' ? 'primary' : outcome === 'lost' ? 'danger' : 'outline'} loading={result.isPending} data-testid={`visit-outcome-${outcome}`} onClick={() => (outcome === 'lost' ? setLosing(true) : result.mutate(outcome))}>
              {t(`visits.outcome.${outcome}`)}
            </Button>
          ))}
        </div>
        {losing && (
          <div className="mt-3 space-y-2" data-testid="visit-lost-reason">
            <OutcomeDetails choice="lost" value={{ lost_reason_id: reason }} onChange={(next) => setReason(next.lost_reason_id ?? '')} />
            <Button variant="danger" className="w-full" disabled={!reason} loading={result.isPending} data-testid="visit-lost-save" onClick={() => result.mutate('lost')}>{t('visits.outcome.lost')}</Button>
          </div>
        )}
      </Modal>
    </RowShell>
  )
}
