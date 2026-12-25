import { Info } from 'lucide-react'
import { cn } from '@/lib/cn'

/** A note that does not take a line: a small icon, the sentence on hover or focus. */
export function Hint({ text, className }: { text: string; className?: string }) {
  return (
    <span className={cn('group relative inline-flex align-middle', className)}>
      <button type="button" aria-label={text} title={text} className="inline-flex size-6 items-center justify-center rounded-full text-[var(--color-ink-subtle)] hover:text-[var(--color-ink)] focus-visible:text-[var(--color-ink)]">
        <Info className="size-3.5" aria-hidden />
      </button>
      <span role="tooltip" className="pointer-events-none absolute start-0 top-full z-20 mt-1 hidden w-max max-w-56 rounded-lg bg-[var(--color-ink)] px-2 py-1 text-[0.8125rem] leading-snug text-[var(--color-surface)] shadow-lg group-focus-within:block group-hover:block">
        {text}
      </span>
    </span>
  )
}
