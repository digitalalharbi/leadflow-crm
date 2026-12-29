import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { INBOUND_KINDS, INBOUND_TROUBLE, syncHealthQuery } from '@/features/syncHealth'
import { cn } from '@/lib/cn'
import { formatNumber, formatRelative } from '@/lib/format'

/**
 * What a pushed source's deliveries came to, by cause, in the source's own card: refused, stale, unreadable, not
 * processed, sent again, already ours. Only a kind that was ever counted is drawn (nothing counted is not a zero), a
 * source we pull has none, and the row is found by this workspace's own integration id on the board it already reads.
 */
export function InboundBlock({ integrationId }: { integrationId: string | null }) {
  const { t, i18n } = useTranslation()
  const board = useQuery({ ...syncHealthQuery, enabled: Boolean(integrationId) })
  const tally = (board.data?.sources ?? []).find((source) => source.id === integrationId)?.inbound
  const kinds = tally ? INBOUND_KINDS.filter((kind) => tally[kind]?.count != null) : []

  if (kinds.length === 0) return null

  return (
    <div className="flex flex-wrap gap-1.5" data-testid="facts-inbound">
      {kinds.map((kind) => {
        const row = tally![kind]
        const trouble = INBOUND_TROUBLE.includes(kind)
        const label = t(`ifacts.inbound.${kind}`)

        return (
          <span
            key={kind}
            data-testid={`facts-inbound-${kind}`}
            title={row.last_at ? `${label} — ${formatRelative(row.last_at, i18n.language)}` : label}
            aria-label={`${label}: ${row.count}`}
            className={cn('inline-flex min-w-0 items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-1 text-[0.8125rem]', trouble && 'text-[var(--color-warning)]')}
          >
            <span className="truncate">{label}</span>
            <span className="tabular-nums" dir="ltr">{formatNumber(row.count ?? 0, i18n.language)}</span>
          </span>
        )
      })}
    </div>
  )
}
