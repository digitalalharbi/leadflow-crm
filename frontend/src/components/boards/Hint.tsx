import { useState } from 'react'
import { Info } from 'lucide-react'
import { cn } from '@/lib/cn'

/**
 * A small info mark with its explanation. Hover and keyboard focus show it by CSS; a tap also does, because iOS and macOS
 * Safari do not focus a button on press, so on a phone the mark would otherwise do nothing. It closes on blur or a second tap.
 */
export function Hint({ text, className }: { text: string; className?: string }) {
  const [open, setOpen] = useState(false)

  return (
    <span className={cn('group relative inline-flex align-middle', className)}>
      <button
        type="button"
        aria-label={text}
        aria-expanded={open}
        title={text}
        onClick={() => setOpen((v) => !v)}
        onBlur={() => setOpen(false)}
        className="inline-flex size-6 items-center justify-center rounded-full text-[var(--color-ink-subtle)] hover:text-[var(--color-ink)] focus-visible:text-[var(--color-ink)]"
      >
        <Info className="size-3.5" aria-hidden />
      </button>
      <span role="tooltip" className={cn('pointer-events-none absolute start-0 top-full z-20 mt-1 w-max max-w-56 rounded-lg bg-[var(--color-ink)] px-2 py-1 text-[0.8125rem] leading-snug text-[var(--color-surface)] shadow-lg group-focus-within:block group-hover:block', open ? 'block' : 'hidden')}>
        {text}
      </span>
    </span>
  )
}
