import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Badge, BoardCard, BoardGrid } from '@/components/ui'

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
          <BoardGrid fill min="12rem" testId={`settings-grid-${group}`}>
            {inGroup.map((c) => (
              <BoardCard
                key={c.key}
                as="article"
                testId={`settings-card-${c.key}`}
                openTestId={c.testId}
                onOpen={c.onOpen}
                title={c.title}
                mark={<span aria-hidden className="grid size-8 shrink-0 place-items-center rounded-xl bg-[var(--brand-soft)] text-[var(--brand-text)] [&>svg]:size-[1.0625rem]">{c.icon}</span>}
                badge={<Badge tone={c.status.tone} className="shrink-0">{c.status.label}</Badge>}
                subtitle={c.line}
              />
            ))}
          </BoardGrid>
        </section>
      ))}
    </div>
  )
}
