import { cn } from '@/lib/cn'

export interface ChipOption { key: string; label: string; color?: string }

/**
 * A filter as clickable options, never a list: one option is on, and choosing it again or "all"
 * clears it. Long names are clipped with the full name on hover, so the row never stretches.
 */
export function FilterChips({ label, options, value, onChange, allLabel, testId, className }: {
  label: string
  options: ChipOption[]
  value: string
  onChange: (key: string) => void
  allLabel: string
  testId?: string
  className?: string
}) {
  const chip = (key: string, text: string, color?: string) => (
    <button
      key={key || 'all'}
      type="button"
      title={text}
      aria-pressed={value === key}
      data-testid={testId ? `${testId}-${key || 'all'}` : undefined}
      onClick={() => onChange(value === key ? '' : key)}
      className={cn(
        'pressable inline-flex min-w-0 max-w-40 items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.875rem] font-medium transition-colors',
        value === key ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]',
      )}
    >
      {color && <span aria-hidden className="size-2 shrink-0 rounded-full" style={{ background: color }} />}
      <span className="truncate" title={text}>{text}</span>
    </button>
  )

  return (
    <div role="group" aria-label={label} data-testid={testId} className={cn('flex min-w-0 flex-wrap items-center gap-1', className)}>
      <span className="t-caption me-1 shrink-0">{label}</span>
      {chip('', allLabel)}
      {options.map((o) => chip(o.key, o.label, o.color))}
    </div>
  )
}

/** A required choice among a few options, as chips: exactly one is on and choosing another moves it. */
export function OptionChips({ label, options, value, onChange, testId, className }: {
  label: string
  options: ChipOption[]
  value: string
  onChange: (key: string) => void
  testId?: string
  className?: string
}) {
  return (
    <div role="radiogroup" aria-label={label} data-testid={testId} className={cn('flex min-w-0 flex-wrap items-center gap-1', className)}>
      {options.map((o) => (
        <button key={o.key} type="button" role="radio" aria-checked={value === o.key} title={o.label} data-testid={testId ? `${testId}-${o.key || 'default'}` : undefined} onClick={() => onChange(o.key)}
          className={cn('pressable min-h-7 min-w-0 max-w-40 truncate leading-6 rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', value === o.key ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
          {o.label}
        </button>
      ))}
    </div>
  )
}
