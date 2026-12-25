import { ArrowDown, ArrowLeft, ArrowRight, Zap } from 'lucide-react'
import type { ReactNode } from 'react'
import { StatusMark } from '@/components/ui'
import { TONE_COLOR, TONE_TINT, type Tone } from '@/components/visual/tones'
import { cn } from '@/lib/cn'

/**
 * The card logic of the product in one strip: what happened (a quiet box with the state's mark), an arrow, and the
 * decision in the state's colour. Side by side where there is room, stacked with a down arrow on a phone, so the
 * same drawing serves the desk and the thumb.
 */
export function ReasonDecision({ tone, markLabel, what, decision, whatTestId, decisionTestId, stacked = false, rtl, className }: {
  tone: Tone
  /** The state's word, shown as the mark's tooltip. */
  markLabel: string
  what: ReactNode
  decision: ReactNode
  whatTestId?: string
  decisionTestId?: string
  /** Always stacked (the phone screens); otherwise stacked below the `sm` width. */
  stacked?: boolean
  rtl?: boolean
  className?: string
}) {
  const isRtl = rtl ?? (typeof document !== 'undefined' && document.documentElement.dir === 'rtl')
  const Side = isRtl ? ArrowLeft : ArrowRight

  return (
    <div className={cn('grid items-stretch gap-1.5', stacked ? 'grid-cols-1' : 'grid-cols-1 sm:grid-cols-[1fr_auto_1fr]', className)}>
      <div className="flex min-w-0 items-start gap-1.5 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2">
        <StatusMark tone={tone} label={markLabel} className="mt-1" />
        <div className="min-w-0 flex-1 text-[0.8125rem] leading-snug text-[var(--color-ink-muted)]" data-testid={whatTestId}>{what}</div>
      </div>
      <ArrowDown className={cn('size-4 self-center justify-self-center text-[var(--color-ink-subtle)]', !stacked && 'sm:hidden')} aria-hidden />
      <Side className={cn('hidden size-4 self-center text-[var(--color-ink-subtle)]', !stacked && 'sm:block')} aria-hidden />
      <div className="flex min-w-0 items-start gap-1.5 rounded-[var(--radius-control)] p-2" style={{ background: TONE_TINT[tone] }}>
        <Zap className="mt-0.5 size-3.5 shrink-0" style={{ color: TONE_COLOR[tone] }} aria-hidden />
        <div className="min-w-0 flex-1 text-[0.875rem] font-semibold leading-snug" data-testid={decisionTestId}>{decision}</div>
      </div>
    </div>
  )
}
