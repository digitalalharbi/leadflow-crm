import { Lock, Users } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge } from '@/components/ui'
import { cn } from '@/lib/cn'
import { percentOf } from '@/components/boards/boardMath'

/** How many of the product's areas a role touches at all: a locked role holds every one, others count areas with an action on. */
export function areasHeld(grants: Record<string, string[]>, resources: string[], locked: boolean): number {
  if (locked) return resources.length

  return resources.filter((r) => (grants[r]?.length ?? 0) > 0).length
}

/**
 * One role as a card: its name with how it was made (built by the workspace, locked), how many areas it reaches as a
 * bar, and how many people hold it. The whole card is the press that opens it; the selected one has a brand ring.
 */
export function RoleCard({
  name, custom, locked, held, total, people, selected, onSelect, testId,
}: {
  name: string
  custom: boolean
  locked: boolean
  held: number
  total: number
  people: number
  selected: boolean
  onSelect: () => void
  testId: string
}) {
  const { t } = useTranslation()
  const share = percentOf(held, total) ?? 0

  return (
    <button
      type="button"
      data-testid={testId}
      data-selected={selected}
      aria-pressed={selected}
      onClick={onSelect}
      title={name}
      className={cn(
        'pressable flex w-full min-w-0 flex-col gap-1.5 rounded-[var(--radius-card)] border bg-[var(--color-surface)] p-2.5 text-start',
        selected ? 'border-[var(--brand)] ring-1 ring-[var(--brand)]' : 'border-[var(--color-line)] hover:border-[var(--brand)]',
      )}
    >
      <span className="flex min-w-0 items-center gap-1.5">
        <span className="min-w-0 flex-1 truncate text-[0.9375rem] font-semibold">{name}</span>
        {custom && <Badge tone="info">{t('access.built')}</Badge>}
        {locked && <Lock className="size-3.5 shrink-0 text-[var(--color-ink-subtle)]" aria-label={t('access.locked')} />}
      </span>
      <span className="h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
        <span className="block h-full rounded-full bg-[var(--brand)]" style={{ width: `${Math.max(held > 0 ? 6 : 0, share)}%` }} />
      </span>
      <span className="flex items-center justify-between gap-2 text-[0.8125rem] text-[var(--color-ink-muted)]">
        <span className="tabular-nums" dir="ltr" data-testid={`${testId}-areas`}>{held}/{total}</span>
        <span className="inline-flex items-center gap-1 tabular-nums"><Users className="size-3.5" aria-hidden />{people}</span>
      </span>
    </button>
  )
}
