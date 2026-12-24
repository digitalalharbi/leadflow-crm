import { ArrowLeft, ArrowRight } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'
import { cn } from '@/lib/cn'
import { TONE_COLOR, TONE_INK, TONE_TINT, type Tone } from '@/components/visual/tones'

/**
 * The card every state in the product is drawn with (the automation board's logic):
 * a head (name and a figure), a drawn "what happened / why" box, an arrow, a "required / decision" box in the
 * state's colour, and the action at the foot. One component so a page never invents its own card.
 *
 * Never a paragraph: both boxes hold one short line each. Long names are clipped with the full name on hover, the
 * card stretches to the row's height (`h-full`), and the arrow turns with the writing direction.
 */
export function BoardCard({
  title, figure, tone = 'neutral', icon: Icon, share, what, whatIcon: WhatIcon, decision, decisionIcon: DecisionIcon, foot, meta, rtl, testId, className,
}: {
  title: string
  /** The number the card is about, shown beside the title. */
  figure?: ReactNode
  tone?: Tone
  icon?: LucideIcon
  /** 0-100: a thin bar under the head, in the state's colour. Leave out when there is no base to measure from. */
  share?: number | null
  what: ReactNode
  whatIcon?: LucideIcon
  decision: ReactNode
  decisionIcon?: LucideIcon
  /** The actions: buttons or links. */
  foot?: ReactNode
  /** Small text at the end of the foot (whose move it is, when). */
  meta?: ReactNode
  /** The page's direction when it is known; otherwise the document's. */
  rtl?: boolean
  testId?: string
  className?: string
}) {
  const isRtl = rtl ?? (typeof document !== 'undefined' && document.documentElement.dir === 'rtl')
  const Arrow = isRtl ? ArrowLeft : ArrowRight
  const color = TONE_COLOR[tone]
  const clamped = share === null || share === undefined || !Number.isFinite(share) ? null : Math.min(100, Math.max(share > 0 ? 4 : 0, Math.round(share)))

  return (
    <article
      data-testid={testId}
      data-tone={tone}
      className={cn('flex h-full min-w-0 flex-col gap-2 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3', className)}
    >
      <header className="flex min-w-0 items-center gap-2">
        {Icon && (
          <span className="grid size-7 shrink-0 place-items-center rounded-full" style={{ background: TONE_TINT[tone], color: TONE_INK[tone] }} aria-hidden>
            <Icon className="size-4" />
          </span>
        )}
        <h3 className="t-small min-w-0 flex-1 truncate font-semibold" title={title}>{title}</h3>
        {figure !== undefined && figure !== null && (
          <span className="shrink-0 text-[1.25rem] font-extrabold tabular-nums leading-none" style={{ color: TONE_INK[tone] === 'var(--color-ink-muted)' ? undefined : color }}>{figure}</span>
        )}
      </header>

      {clamped !== null && (
        <div className="h-1 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
          <span className="block h-full rounded-full" style={{ width: `${clamped}%`, background: color }} />
        </div>
      )}

      <div className="grid flex-1 grid-cols-[1fr_auto_1fr] items-stretch gap-1.5">
        <div data-part="what" className="flex min-w-0 items-start gap-1 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2 text-[0.8125rem] leading-snug text-[var(--color-ink-muted)]">
          {WhatIcon && <WhatIcon className="mt-0.5 size-3.5 shrink-0" aria-hidden />}
          <span className="min-w-0 break-words">{what}</span>
        </div>
        <Arrow className="size-4 self-center text-[var(--color-ink-subtle)]" aria-hidden />
        <div data-part="decision" className="flex min-w-0 items-start gap-1 rounded-[var(--radius-control)] p-2 text-[0.8125rem] leading-snug" style={{ background: TONE_TINT[tone] }}>
          {DecisionIcon && <DecisionIcon className="mt-0.5 size-3.5 shrink-0" style={{ color }} aria-hidden />}
          <span className="min-w-0 break-words">{decision}</span>
        </div>
      </div>

      {(foot || meta) && (
        <footer className="mt-auto flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-[0.8125rem] font-semibold">
          {foot}
          {meta && <span className="ms-auto min-w-0 truncate font-normal text-[var(--color-ink-subtle)]">{meta}</span>}
        </footer>
      )}
    </article>
  )
}

/**
 * The grid cards sit in: tracks stretch to fill the row (`auto-fit` collapses empty ones, so the last row never leaves a
 * blank cell) and every card in a row is the height of the tallest.
 */
export function BoardGrid({ children, min = '15rem', className, testId }: { children: ReactNode; min?: string; className?: string; testId?: string }) {
  return (
    <div data-testid={testId} className={cn('grid auto-rows-fr gap-2', className)} style={{ gridTemplateColumns: `repeat(auto-fit, minmax(min(${min}, 100%), 1fr))` }}>
      {children}
    </div>
  )
}
