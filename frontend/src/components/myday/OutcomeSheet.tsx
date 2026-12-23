import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Button, Modal, Textarea } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { recordOutcome, type Outcome } from '@/features/work'
import type { DayItem, MyDayBoard } from '@/features/myDay'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { Link } from 'react-router-dom'

/** The results a call can end in without a second question. Sales, losses and visits have their own screens. */
export const SHEET_OUTCOMES: Outcome[] = ['interested', 'contacted', 'no_answer', 'call_later']

type When = 'default' | 'hour' | 'tonight' | 'tomorrow' | 'three_days'

/**
 * What came of the call, and when to call again — one sheet, one press.
 *
 * The server records the result, moves the stage and books (or moves) the one open reminder in a single
 * transaction, so a rep who taps a result and a time has finished the lead.
 */
export function OutcomeSheet({ item, snooze, onClose }: { item: DayItem | null; snooze: MyDayBoard['snooze']; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [outcome, setOutcome] = useState<Outcome>('contacted')
  const [when, setWhen] = useState<When>('default')
  const [note, setNote] = useState('')

  const at = (): string | undefined => {
    if (when === 'default') return undefined
    if (when === 'three_days') return new Date(Date.now() + 3 * 86_400_000).toISOString()

    return snooze[when]
  }

  const save = useMutation({
    mutationFn: () => recordOutcome({ lead_id: item!.id, outcome, note: note || undefined, follow_up_at: at() }),
    onSuccess: () => {
      toast(t(`work.recorded.${outcome}`), 'success')
      for (const key of ['my-day', 'work-summary', 'work-next', 'leads', 'follow-up-counts']) void queryClient.invalidateQueries({ queryKey: [key] })
      setNote('')
      setWhen('default')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Modal
      open={item !== null}
      onClose={onClose}
      title={item?.name ?? ''}
      size="sm"
      footer={<Button onClick={() => save.mutate()} loading={save.isPending} data-testid="sheet-save">{t('myDay.sheet.save')}</Button>}
    >
      <div className="space-y-3" data-testid="outcome-sheet">
        <OptionChips
          label={t('myDay.sheet.result')}
          testId="sheet-outcome"
          value={outcome}
          onChange={(key) => setOutcome(key as Outcome)}
          options={SHEET_OUTCOMES.map((key) => ({ key, label: t(`work.outcome.${key}`) }))}
        />
        <OptionChips
          label={t('myDay.sheet.next')}
          testId="sheet-when"
          value={when}
          onChange={(key) => setWhen(key as When)}
          options={(['default', 'hour', 'tonight', 'tomorrow', 'three_days'] as const).map((key) => ({ key, label: t(`myDay.when.${key}`) }))}
        />
        <Textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)} placeholder={t('myDay.sheet.note')} aria-label={t('myDay.sheet.note')} />
        <Link to={`/leads/${item?.id ?? ''}`} className="t-caption underline" data-testid="sheet-more">{t('myDay.sheet.more')}</Link>
      </div>
    </Modal>
  )
}
