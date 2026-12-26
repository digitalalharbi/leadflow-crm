import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { DATE_PRESETS, presetRange, rangeKey, type DatePreset } from '@/lib/dateRange'

/**
 * One date filter for every screen: the preset is a button, never a list. Choosing one sets both ends; the two day fields
 * stay beside them for any other period, so a custom range is typed where it is read.
 */
export function DateRangeBar({
  from,
  to,
  onChange,
  className,
  testId = 'date-range',
}: {
  from: string
  to: string
  onChange: (range: { from: string; to: string }) => void
  className?: string
  testId?: string
}) {
  const { t } = useTranslation()
  const active = rangeKey(from, to)
  const options: Array<DatePreset | 'all'> = ['all', ...DATE_PRESETS]

  return (
    <div className={cn('flex items-center gap-1 overflow-x-auto overscroll-x-contain [scrollbar-width:none] max-sm:snap-x [&::-webkit-scrollbar]:hidden sm:flex-wrap sm:gap-1.5 sm:overflow-visible', className)} data-testid={testId} data-scroll-area>
      {options.map((key) => (
        <button
          key={key}
          type="button"
          aria-pressed={active === key}
          data-testid={`${testId}-${key}`}
          title={t(`dateRange.${key}`)}
          onClick={() => onChange(key === 'all' ? { from: '', to: '' } : presetRange(key))}
          className={cn(
            'shrink-0 snap-start rounded-[var(--radius-control)] px-2.5 py-1 text-center text-[0.8125rem] font-medium whitespace-nowrap transition-colors sm:px-3 sm:text-[0.875rem]',
            active === key
              ? 'bg-[var(--brand-soft)] text-[var(--brand)]'
              : 'text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-sunken)] hover:text-[var(--color-ink)]',
          )}
        >
          {t(`dateRange.${key}`)}
        </button>
      ))}
    </div>
  )
}
