import { GitCompareArrows } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'

/**
 * One press to set every report tab against the period before it. The tabs read the choice from the same place, so a
 * figure and its change cannot be on while the board beside it is off. Off is a plain period with no change shown.
 */
export function CompareToggle({ value, onChange, disabled = false, testId = 'report-compare' }: { value: boolean; onChange: (next: boolean) => void; disabled?: boolean; testId?: string }) {
  const { t } = useTranslation()
  const on = value && !disabled

  return (
    <button type="button" aria-pressed={on} disabled={disabled} onClick={() => onChange(!value)} data-testid={testId}
      className={cn('pressable inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-[0.9375rem] font-medium disabled:opacity-50',
        on ? 'bg-[var(--brand-soft)] text-[var(--brand)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
      <GitCompareArrows className="size-4" aria-hidden />{t('boards.compare')}
    </button>
  )
}
