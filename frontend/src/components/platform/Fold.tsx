import { useState, type ReactNode } from 'react'
import { ChevronDown } from 'lucide-react'
import { cn } from '@/lib/cn'

/**
 * A section that folds into one line: title, a small summary pill, and a chevron. Used to keep a long owner page short
 * (the company page) without dropping anything: the body mounts when opened and is gone when closed.
 */
export function Fold({ title, summary, defaultOpen = false, testId, children }: { title: ReactNode; summary?: ReactNode; defaultOpen?: boolean; testId?: string; children: ReactNode }) {
  const [open, setOpen] = useState(defaultOpen)

  return (
    <section className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface-sunken)]" data-testid={testId} data-open={open}>
      <button type="button" aria-expanded={open} onClick={() => setOpen((v) => !v)} data-testid={testId ? `${testId}-toggle` : undefined} className="pressable flex min-h-11 w-full min-w-0 items-center gap-2 px-3 py-2 text-start">
        <span className="label-caps min-w-0 flex-1 truncate">{title}</span>
        {summary !== undefined && <span className="shrink-0 rounded-full bg-[var(--color-surface)] px-2 py-0.5 text-[0.75rem] font-bold tabular-nums">{summary}</span>}
        <ChevronDown className={cn('size-4 shrink-0 transition-transform', open && 'rotate-180')} aria-hidden />
      </button>
      {open && <div className="min-w-0 px-3 pb-3">{children}</div>}
    </section>
  )
}
