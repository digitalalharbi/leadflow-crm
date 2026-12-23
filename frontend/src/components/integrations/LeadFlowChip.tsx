import { useQuery } from '@tanstack/react-query'
import { Users } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { integrationHealthQuery } from '@/features/integrationState'
import type { HealthRow } from '@/components/integrations/IntegrationGrid'
import type { AdPlatformKey } from '@/features/campaigns'
import { formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'

export type LeadFlowTone = 'off' | 'waiting' | 'ok' | 'error'

/** One state for the lead intake of a platform, from the same health row the integrations list reads. */
export function leadFlowTone(row: Partial<HealthRow> | undefined): LeadFlowTone {
  if (!row || !row.configured) return 'off'
  if (row.needs_reconnect || row.last_error) return 'error'
  if ((row.events ?? 0) > 0 || row.last_event_at) return 'ok'

  return 'waiting'
}

const DOT: Record<LeadFlowTone, string> = {
  off: 'bg-[var(--color-border-strong)]',
  waiting: 'bg-[var(--color-warning)]',
  ok: 'bg-[var(--color-success)]',
  error: 'bg-[var(--color-danger)]',
}

/**
 * Whether this platform's leads are arriving, as one chip: an icon, a state colour and a short word.
 * The detail (last lead, count, the provider's own error) is the tooltip, never a line of text.
 */
export function LeadFlowChip({ platform }: { platform: AdPlatformKey }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery(integrationHealthQuery)
  const row = (data?.integrations as Array<Partial<HealthRow>> | undefined)?.find((r) => r.key === platform)
  const tone = leadFlowTone(row)

  const detail = [
    t(`adConnections.flow.hint.${tone}`),
    row?.last_event_at ? t('adConnections.flow.lastLead', { when: formatRelative(row.last_event_at, i18n.language) }) : null,
    row?.last_sync_at ? t('adConnections.flow.lastPull', { when: formatRelative(row.last_sync_at, i18n.language) }) : null,
    typeof row?.events === 'number' && row.events > 0 ? t('adConnections.flow.count', { count: row.events }) : null,
    row?.last_error ?? null,
  ].filter(Boolean).join('\n')

  return (
    <span
      className="inline-flex items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]"
      title={detail}
      data-testid={`lead-flow-${platform}`}
      data-tone={tone}
    >
      <Users className="size-3.5" aria-hidden />
      <span className={cn('size-2 rounded-full', DOT[tone])} aria-hidden />
      {t(`adConnections.flow.${tone}`)}
    </span>
  )
}
