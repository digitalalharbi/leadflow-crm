import type { ReactNode } from 'react'
import { cn } from '@/lib/cn'

/**
 * A row of tabs, as a segmented control rather than as underlines.
 *
 * Underlined tabs are a navigation pattern borrowed from documents: they say
 * "there is more of this page below". A segmented pill says "this is one of
 * these", which is what a project's Overview and Development actually are —
 * two views of the same thing, not two pages.
 *
 * Built here rather than hand-rolled per screen because it had been hand-rolled
 * three times already, and the three were slightly different sizes.
 */
export interface TabItem<T extends string = string> {
  key: T
  label: ReactNode
  /** A count beside the label, for the tabs where "how many" is the question. */
  count?: number
}

export function Tabs<T extends string>({
  items,
  value,
  onChange,
  className,
  testId,
  dense,
}: {
  dense?: boolean
  items: TabItem<T>[]
  value: T
  onChange: (key: T) => void
  className?: string
  testId?: string
}) {
  return (
    <div
      role="tablist"
      data-testid={testId}
      className={cn(
        // Tabs wrap onto rows rather than scrolling sideways, at every width, so every one is in view and the page never swipes.
        'inline-flex max-w-full flex-wrap items-center gap-0.5 max-sm:flex',
        'rounded-[var(--radius-pill)] bg-[var(--color-surface-muted)] p-1',
        className,
      )}
    >
      {items.map((item) => {
        const active = item.key === value

        return (
          <button
            key={item.key}
            type="button"
            role="tab"
            aria-selected={active}
            data-testid={`tab-${item.key}`}
            title={typeof item.label === 'string' ? item.label : undefined}
            onClick={() => onChange(item.key)}
            className={cn(
              'pressable inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap',
              'rounded-[var(--radius-pill)] px-3.5 py-1.5 text-[0.9375rem] font-medium transition-colors',
              dense && 'max-sm:px-2 max-sm:py-1 max-sm:text-[0.8125rem]',
              active
                ? // The active tab is a raised white chip, which is the same
                  // relationship the cards have to the canvas.
                  'bg-[var(--color-surface)] text-[var(--color-ink)] shadow-[var(--shadow-card)]'
                : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]',
            )}
          >
            {item.label}
            {item.count !== undefined && (
              <span
                className={cn(
                  'tabular-nums rounded-[var(--radius-pill)] px-1.5 text-[0.8125rem]',
                  active
                    ? 'bg-[var(--brand-soft)] text-[var(--brand)]'
                    : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)]',
                )}
              >
                {item.count}
              </span>
            )}
          </button>
        )
      })}
    </div>
  )
}
