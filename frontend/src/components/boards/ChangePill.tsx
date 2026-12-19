import { ArrowDownRight, ArrowUpRight, Minus } from 'lucide-react'
import { changeKind, formatChange } from './boardMath'
import { cn } from '@/lib/cn'

/**
 * The stock-style change pill: green up, red down, grey when flat, and a quiet dash when there is
 * nothing to compare — which is never drawn as 0% or as a fall.
 */
export function ChangePill({ change, invert = false, className }: { change: number | null; invert?: boolean; className?: string }) {
  const kind = changeKind(change, invert)
  const Icon = kind === 'flat' || kind === 'none' ? Minus : (change as number) > 0 ? ArrowUpRight : ArrowDownRight

  return (
    <span
      dir="ltr"
      data-testid="change-pill"
      data-kind={kind}
      className={cn(
        'inline-flex min-w-14 items-center justify-center gap-0.5 rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold tabular-nums',
        kind === 'good' && 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]',
        kind === 'bad' && 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]',
        (kind === 'flat' || kind === 'none') && 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
        className,
      )}
    >
      <Icon className="size-3" aria-hidden />
      {formatChange(change)}
    </span>
  )
}
