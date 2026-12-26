import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { cn } from '@/lib/cn'
import { TONE_INK, type Tone } from '@/components/visual/tones'

export interface MetricItem {
  key: string
  label: string
  /** null or undefined is a dash, never a zero. */
  value: ReactNode
  tone?: Tone
  /** Where the figure leads: the list it counts (the card count equals the list it opens). */
  href?: string
  onClick?: () => void
  /** The definition, period and source, as a tooltip rather than a line of text. */
  hint?: string
  /** Test ids, so a page keeps the ids its specs already use. */
  testId?: string
  valueTestId?: string
  /** A small extra beside the figure: a change pill, a trend mark. */
  extra?: ReactNode
}

/**
 * The few figures that matter, in one frame and one line (they wrap into a two-column grid on a phone, they never
 * scroll sideways). One strip replaces a row of stat cards: one border, dividers between figures, no card inside a card.
 */
export function MetricStrip({ items, testId, className }: { items: MetricItem[]; testId?: string; className?: string }) {
  return (
    <div data-testid={testId} role="group" className={cn('grid min-w-0 grid-cols-[repeat(auto-fit,minmax(5.5rem,1fr))] overflow-hidden rounded-[var(--radius-card)] border border-[var(--color-border)] bg-[var(--color-surface-raised)] sm:[grid-template-columns:repeat(auto-fit,minmax(9rem,1fr))]', className)}>
      {items.map((item) => {
        const empty = item.value === null || item.value === undefined || item.value === ''
        const inner = (
          <>
            <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={item.hint ?? item.label}>{item.label}</span>
            <span className="flex min-w-0 items-center justify-between gap-2">
              <b className="block min-w-0 truncate text-[1.25rem] font-bold leading-tight tabular-nums" dir="ltr" data-testid={item.valueTestId} style={{ color: empty ? undefined : TONE_INK[item.tone ?? 'neutral'], textAlign: 'start' }}>{empty ? '—' : item.value}</b>
              {item.extra}
            </span>
          </>
        )
        const cell = 'min-w-0 border-b border-s border-[var(--color-border)] px-[var(--row-px)] py-1.5 text-start first:border-s-0'

        return item.href ? (
          <Link key={item.key} to={item.href} data-testid={item.testId ?? `metric-${item.key}`} data-tone={item.tone ?? 'neutral'} className={cn(cell, 'hover:bg-[var(--color-chrome-fill)]')}>{inner}</Link>
        ) : item.onClick ? (
          <button key={item.key} type="button" onClick={item.onClick} data-testid={item.testId ?? `metric-${item.key}`} data-tone={item.tone ?? 'neutral'} className={cn(cell, 'hover:bg-[var(--color-chrome-fill)]')}>{inner}</button>
        ) : (
          <div key={item.key} data-testid={item.testId ?? `metric-${item.key}`} data-tone={item.tone ?? 'neutral'} className={cell}>{inner}</div>
        )
      })}
    </div>
  )
}
