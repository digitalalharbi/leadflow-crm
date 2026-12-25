import type { LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'
import { cn } from '@/lib/cn'
import { TONE_INK, TONE_TINT, type Tone } from '@/components/visual/tones'

/**
 * A figure with its name, as one rounded pill: the smallest unit a row of numbers is made of. An absent figure is
 * a dash, never a zero. The name is clipped with a tooltip so a long one never widens the row.
 */
export function MetricPill({ label, value, tone = 'neutral', icon: Icon, className, testId }: {
  label: string
  value: ReactNode
  tone?: Tone
  icon?: LucideIcon
  className?: string
  testId?: string
}) {
  const empty = value === null || value === undefined || value === ''

  return (
    <span data-testid={testId} data-tone={tone} title={label} className={cn('inline-flex min-w-0 max-w-full items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[0.875rem]', className)} style={{ background: TONE_TINT[tone], color: TONE_INK[tone] }}>
      {Icon && <Icon className="size-3.5 shrink-0" aria-hidden />}
      <span className="min-w-0 truncate opacity-80">{label}</span>
      <b className="shrink-0 font-bold tabular-nums">{empty ? '—' : value}</b>
    </span>
  )
}
