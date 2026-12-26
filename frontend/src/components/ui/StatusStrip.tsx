import type { LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'
import { cn } from '@/lib/cn'
import { TONE_INK, TONE_TINT, type Tone } from '@/components/visual/tones'

/**
 * One shared state for many things, said once. Nine platforms waiting for the owner are one strip with a count and one
 * action, not nine identical cards. The strip is a single line (it clips, it never grows); the detail is behind `onOpen`.
 */
export function StatusStrip({ tone = 'warn', icon: Icon, label, count, detail, action, onOpen, testId, className }: {
  tone?: Tone
  icon?: LucideIcon
  label: string
  count?: number | null
  /** The names the state covers, shown clipped; the full list belongs in the drawer. */
  detail?: string | null
  action?: ReactNode
  onOpen?: () => void
  testId?: string
  className?: string
}) {
  const main = (
    <>
      {Icon && <Icon className="size-4 shrink-0" aria-hidden />}
      <span className="min-w-0 truncate font-semibold" title={detail ? `${label} — ${detail}` : label}>{label}</span>
      {count !== undefined && count !== null && <b className="shrink-0 tabular-nums" dir="ltr">{count}</b>}
      {detail && <span className="hidden min-w-0 flex-1 truncate opacity-80 sm:block">{detail}</span>}
    </>
  )
  const target = 'flex min-w-0 flex-1 items-center gap-2 text-start'

  return (
    <div role="status" data-testid={testId} data-tone={tone} className={cn('flex min-h-[var(--row-h)] min-w-0 items-center gap-2 rounded-[var(--radius-card)] px-[var(--row-px)] py-1 text-[0.9375rem]', className)} style={{ background: TONE_TINT[tone], color: TONE_INK[tone] }}>
      {onOpen ? <button type="button" onClick={onOpen} className={target}>{main}</button> : <div className={target}>{main}</div>}
      {action && <span className="shrink-0">{action}</span>}
    </div>
  )
}
