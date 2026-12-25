import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { formatNumber } from '@/lib/format'
import type { CampaignBoardRow, TrackingLink } from '@/features/tracking'
import { BoardGrid } from '@/components/ui'
import type { LinkCardActions } from './LinkStateCard'
import { LinkRow } from './LinkRow'

/**
 * A campaign's links side by side. The campaign leads the card; each link keeps its own card beneath, and the one that is ahead
 * is marked only when there are enough clicks on two links to compare — a lucky handful is never announced as a winner.
 */
export function CampaignBoard({ rows, links, actionsFor, canEdit, sparks }: {
  rows: CampaignBoardRow[]
  links: TrackingLink[]
  actionsFor: (link: TrackingLink) => LinkCardActions
  canEdit: boolean
  sparks?: Record<string, { clicks: number[]; leads: number[] }>
}) {
  const { t, i18n } = useTranslation()
  const byId = new Map(links.map((l) => [l.id, l]))

  return (
    <div className="space-y-4" data-testid="campaign-board">
      {rows.map((row) => (
        <section key={row.campaign?.id ?? 'none'} data-testid={`campaign-${row.campaign?.id ?? 'none'}`} className="space-y-2">
          <header className="flex flex-wrap items-center justify-between gap-2">
            <h3 className="min-w-0 truncate font-extrabold" title={row.campaign?.name}>{row.campaign?.name ?? t('linkCentre.board.noCampaign')}</h3>
            <dl className="flex items-center gap-3 text-[0.875rem]">
              {([['clicks', row.clicks], ['leads', row.leads]] as const).map(([k, v]) => (
                <div key={k} className="flex items-baseline gap-1"><dd className="font-extrabold tabular-nums">{formatNumber(v, i18n.language)}</dd><dt className="text-[var(--color-ink-subtle)]">{t(`linkCentre.board.${k}`)}</dt></div>
              ))}
              <div className="flex items-baseline gap-1"><dd className="font-extrabold tabular-nums" dir="ltr">{row.conversion === null ? '—' : `${row.conversion}%`}</dd><dt className="text-[var(--color-ink-subtle)]">{t('linkCentre.board.conv')}</dt></div>
            </dl>
          </header>
          <BoardGrid min="17rem">
            {row.link_ids.map((id) => byId.get(id)).filter((l): l is TrackingLink => l !== undefined).map((link) => (
              <LinkRow key={link.id} link={link} ahead={row.ahead === link.id} spark={sparks?.[link.id]} actions={actionsFor(link)} canEdit={canEdit} />
            ))}
          </BoardGrid>
        </section>
      ))}
      <p className="flex justify-center"><Hint text={t('linkCentre.method.clicks')} /></p>
    </div>
  )
}
