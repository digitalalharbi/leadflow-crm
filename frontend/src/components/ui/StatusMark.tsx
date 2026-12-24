import type { LucideIcon } from 'lucide-react'
import { cn } from '@/lib/cn'
import { TONE_COLOR, TONE_INK, TONE_TINT, type Tone } from '@/components/visual/tones'

/**
 * A small coloured mark that says a state without a word: a dot (or an icon in a disc) in the state's colour.
 * The word is the tooltip and the accessible name, never a line beside it.
 */
export function StatusMark({ tone = 'neutral', label, icon: Icon, pulse = false, className, testId }: {
  tone?: Tone
  label: string
  icon?: LucideIcon
  pulse?: boolean
  className?: string
  testId?: string
}) {
  return (
    <span role="img" aria-label={label} title={label} data-tone={tone} data-testid={testId} className={cn('inline-grid shrink-0 place-items-center align-middle', Icon ? 'size-5 rounded-full' : 'size-2.5 rounded-full', className)} style={{ background: Icon ? TONE_TINT[tone] : TONE_COLOR[tone], color: TONE_INK[tone] }}>
      {Icon && <Icon className="size-3" aria-hidden />}
      {pulse && !Icon && <span aria-hidden className="absolute size-2.5 animate-ping rounded-full opacity-40" style={{ background: TONE_COLOR[tone] }} />}
    </span>
  )
}
