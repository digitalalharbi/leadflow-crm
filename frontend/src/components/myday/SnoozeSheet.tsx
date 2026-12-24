import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, Modal } from '@/components/ui'
import { SNOOZE_REASONS, type DayItem, type MyDayBoard, type SnoozeReason } from '@/features/myDay'

const WHEN = ['hour', 'tonight', 'tomorrow', 'three_days'] as const
type When = (typeof WHEN)[number]

/**
 * Putting a follow-up off needs a reason and a date: a promise that slips without either is how a lead goes quiet
 * unseen. The reason is kept on the lead's timeline by the server.
 */
export function SnoozeSheet({ item, snooze, busy, onClose, onSave }: {
  item: DayItem | null
  snooze: MyDayBoard['snooze']
  busy: boolean
  onClose: () => void
  onSave: (until: string, reason: SnoozeReason) => void
}) {
  const { t } = useTranslation()
  const [reason, setReason] = useState<SnoozeReason>('asked_later')
  const [when, setWhen] = useState<When>('tomorrow')

  const until = () => (when === 'three_days' ? new Date(Date.now() + 3 * 86_400_000).toISOString() : snooze[when])

  return (
    <Modal
      open={item !== null}
      onClose={onClose}
      title={item?.name ?? ''}
      size="sm"
      footer={<Button onClick={() => onSave(until(), reason)} loading={busy} data-testid="snooze-save">{t('myDay.snooze.save')}</Button>}
    >
      <div className="space-y-3" data-testid="snooze-sheet">
        <OptionChips label={t('myDay.snooze.why')} testId="snooze-reason" value={reason} onChange={(k) => setReason(k as SnoozeReason)}
          options={SNOOZE_REASONS.map((k) => ({ key: k, label: t(`myDay.snooze.reasons.${k}`) }))} />
        <OptionChips label={t('myDay.snooze.until')} testId="snooze-when" value={when} onChange={(k) => setWhen(k as When)}
          options={WHEN.map((k) => ({ key: k, label: t(`myDay.when.${k}`) }))} />
      </div>
    </Modal>
  )
}
