import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Badge } from '@/components/ui'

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
  /** Test id of the card's one press. */
  testId: string
  /** Which cluster it sits in; a card without one joins the first. */
  group?: SettingsGroup
}

export const SETTINGS_GROUPS = ['workspace', 'leads', 'messaging', 'account'] as const
export type SettingsGroup = (typeof SETTINGS_GROUPS)[number]

/** Cards in their clusters, in the clusters' fixed order; an empty cluster is not drawn. */
export function groupCards(cards: HomeCard[]): Array<{ group: SettingsGroup; cards: HomeCard[] }> {
  return SETTINGS_GROUPS
    .map((group) => ({ group, cards: cards.filter((c) => (c.group ?? 'workspace') === group) }))
    .filter((g) => g.cards.length > 0)
}

/**
 * The settings home as a board: cards in four clusters, each card one press. A card is a mark, a
 * name, a status chip and one line of what is set now (a dash when unknown); the whole card opens its
 * section, so there is no second control to find. Two to a row on a phone and the names clip with
 * the full name on hover. A card the person cannot use is not drawn, so nothing here is a dead control.
 */
export function SettingsHome({ cards }: { cards: HomeCard[] }) {
  const { t } = useTranslation()

  return (
    <div className="space-y-4" data-testid="settings-home">
      {groupCards(cards).map(({ group, cards: inGroup }) => (
        <section key={group} data-testid={`settings-group-${group}`} aria-label={t(`setHome.group.${group}`)}>
          <h2 className="t-caption mb-1.5 px-1 font-semibold">{t(`setHome.group.${group}`)}</h2>
          <ul className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10.5rem),1fr))] gap-2.5">
            {inGroup.map((c) => (
              <li key={c.key} data-testid={`settings-card-${c.key}`} className="flex min-w-0">
                <button
                  type="button"
                  data-testid={c.testId}
                  onClick={c.onOpen}
                  title={c.title}
                  className="pressable flex w-full min-w-0 flex-col gap-2 rounded-2xl border border-[var(--color-line)] bg-[var(--color-surface)] p-3 text-start hover:border-[var(--brand)]"
                >
                  <span className="flex min-w-0 items-center gap-2">
                    <span aria-hidden className="grid size-8 shrink-0 place-items-center rounded-xl bg-[var(--brand-soft)] text-[var(--brand-text)] [&>svg]:size-[1.0625rem]">{c.icon}</span>
                    <span className="min-w-0 flex-1 truncate font-semibold">{c.title}</span>
                  </span>
                  <span className="flex min-w-0 items-center gap-1.5">
                    <Badge tone={c.status.tone} className="shrink-0">{c.status.label}</Badge>
                    <span className="min-w-0 flex-1 truncate text-[0.875rem] text-[var(--color-ink-muted)]" title={c.line}>{c.line}</span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </section>
      ))}
    </div>
  )
}
