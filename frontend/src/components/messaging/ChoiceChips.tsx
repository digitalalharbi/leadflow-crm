import type { ReactNode } from 'react'
import { cn } from '@/lib/cn'

export interface Choice<T extends string> { key: T; label: ReactNode; title?: string }

/**
 * One choice among a few, as chips the person taps — the product has no dropdowns.
 * Wraps rather than scrolls, so it fits a phone at any width.
 */
export function ChoiceChips<T extends string>({
  value, onChange, options, label, testId, tone = 'brand',
}: {
  value: T
  onChange: (next: T) => void
  options: Choice<T>[]
  label: string
  testId?: string
  tone?: 'brand' | 'soft'
}) {
  return (
    <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label={label} data-testid={testId}>
      {options.map((option) => (
        <button
          key={option.key}
          type="button"
          role="radio"
          aria-checked={value === option.key}
          title={option.title ?? (typeof option.label === 'string' ? option.label : undefined)}
          onClick={() => onChange(option.key)}
          className={cn(
            'max-w-full truncate rounded-full px-3 py-1.5 text-[0.875rem] font-medium transition-colors',
            value === option.key
              ? tone === 'brand' ? 'bg-[var(--brand)] text-[var(--brand-contrast)]' : 'bg-[var(--brand-soft)] text-[var(--brand-text)]'
              : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] shadow-[var(--shadow-card)] hover:text-[var(--color-ink)]',
          )}
        >
          {option.label}
        </button>
      ))}
    </div>
  )
}
