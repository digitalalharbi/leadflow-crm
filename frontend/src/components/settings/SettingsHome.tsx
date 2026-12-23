import type { ReactNode } from 'react'
import { ArrowLeft } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge } from '@/components/ui'
import { cn } from '@/lib/cn'

export type HomeTone = 'neutral' | 'success' | 'warning' | 'danger' | 'info'

export interface HomeCard {
  key: string
  icon: ReactNode
  title: string
  /** The chip at the head: where this section stands. A dash when it is not measured. */
  status: { label: string; tone: HomeTone }
  /** One line of what is set now; a dash when nothing is known. */
  line: string
  onOpen: () => void
  /** Test id of the action at the foot. */
  testId: string
}

/**
 * The settings home as a board: one card per area, each with the same four parts — a head (mark,
 * name, status chip), one line of the current state, and the action at the foot. A card the person
 * cannot use is not drawn at all, so nothing here is a dead control.
 */
export function SettingsHome({ cards }: { cards: HomeCard[] }) {
  const { t } = useTranslation()

  return (
    <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,15rem),1fr))] gap-3" data-testid="settings-home">
      {cards.map((c) => (
        <li key={c.key} data-testid={`settings-card-${c.key}`} className="flex min-w-0 flex-col gap-3 rounded-2xl border border-[var(--color-line)] bg-[var(--color-surface)] p-3.5">
          <div className="flex min-w-0 items-center gap-2.5">
            <span aria-hidden className="grid size-9 shrink-0 place-items-center rounded-xl bg-[var(--brand-soft)] text-[var(--brand-text)] [&>svg]:size-[1.125rem]">{c.icon}</span>
            <h2 className="min-w-0 flex-1 truncate font-semibold" title={c.title}>{c.title}</h2>
            <Badge tone={c.status.tone} className="shrink-0">{c.status.label}</Badge>
          </div>
          <p className="min-h-5 truncate text-[0.9375rem] text-[var(--color-ink-muted)]" title={c.line}>{c.line}</p>
          <div className="mt-auto flex border-t border-[var(--color-line)] pt-2">
            <button
              type="button"
              data-testid={c.testId}
              onClick={c.onOpen}
              className={cn('pressable ms-auto inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.875rem] font-medium text-[var(--color-ink)] hover:bg-[var(--brand)] hover:text-[var(--brand-ink)]')}
            >
              {t('setHome.open')}
              <ArrowLeft aria-hidden className="size-4 rtl:rotate-0 ltr:rotate-180" />
            </button>
          </div>
        </li>
      ))}
    </ul>
  )
}
