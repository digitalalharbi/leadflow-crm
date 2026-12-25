import type { ComponentProps } from 'react'
import { MetricPill } from '@/components/ui'
import { cn } from '@/lib/cn'

/** A figure that does something when pressed: it filters the list it counts, or opens what it stands for. */
export function ActionPill({ onPress, pressed, testId, ...pill }: ComponentProps<typeof MetricPill> & { onPress: () => void; pressed?: boolean }) {
  return (
    <button type="button" onClick={onPress} aria-pressed={pressed} data-testid={testId ? `${testId}-action` : undefined} className={cn('pressable min-w-0 max-w-full rounded-full', pressed && 'ring-2 ring-[var(--brand)]')}>
      <MetricPill {...pill} testId={testId} />
    </button>
  )
}
