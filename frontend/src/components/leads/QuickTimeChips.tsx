import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { QUICK_TIME_KEYS, quickTime, toLocalInput, type QuickTimeKey } from '@/lib/quickTimes'

/** When to come back, as chips: choosing one writes the time into the field beside it. */
export function QuickTimeChips({ value, onPick, testId = 'quick-time' }: { value: string; onPick: (local: string) => void; testId?: string }) {
  const { t } = useTranslation()
  const current = QUICK_TIME_KEYS.find((key) => toLocalInput(quickTime(key)).slice(0, 10) === value.slice(0, 10) && toLocalInput(quickTime(key)).slice(11, 13) === value.slice(11, 13)) ?? ''

  return (
    <OptionChips
      label={t('leadsHub.when.label')}
      testId={testId}
      value={current}
      options={QUICK_TIME_KEYS.map((key: QuickTimeKey) => ({ key, label: t(`leadsHub.when.${key}`) }))}
      onChange={(key) => onPick(toLocalInput(quickTime(key as QuickTimeKey)))}
    />
  )
}
