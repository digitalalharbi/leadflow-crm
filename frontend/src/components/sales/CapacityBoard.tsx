import { useQuery } from '@tanstack/react-query'
import { Users } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CompactList, CompactRow } from '@/components/ui'
import { fetchCapacity, type CapacityRow } from '@/features/workspace360'
import { formatNumber } from '@/lib/formatNumber'
import { can, useAuth } from '@/stores/auth'

/**
 * Who is carrying what: each person's open leads with their share of the team's, and the stalled and overdue among
 * them. Every figure opens the leads it counted. Seen only by someone who sees all leads; absent data shows "—".
 */
export function CapacityBoard() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const allowed = can.seeAllLeads(user)
  const { data } = useQuery({ queryKey: ['sales-capacity'], queryFn: fetchCapacity, enabled: allowed })

  if (!allowed || !data || data.people.length === 0) return null

  const median = data.team.median_open
  const heavy = (r: CapacityRow) => median !== null && median > 0 && r.open > median * 1.5

  return (
    <Card className="mb-4" data-testid="sales-capacity">
      <div className="flex items-center justify-between gap-2 px-3 pt-3">
        <span className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><Users className="size-4 text-[var(--brand)]" aria-hidden />{t('capacity.title')}</span>
        <Link to="/leads?unassigned=1" className="text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="capacity-unassigned">{t('capacity.unassigned', { count: data.unassigned })}</Link>
      </div>
      <CompactList testId="capacity-list">
        {data.people.map((r) => (
          <CompactRow
            key={r.user.id}
            testId={`capacity-${r.user.id}`}
            tone={heavy(r) ? 'warn' : 'neutral'}
            mark={heavy(r) ? t('capacity.heavy') : t('capacity.fine')}
            title={r.user.name}
            subtitle={r.share === null ? '—' : t('capacity.share', { n: formatNumber(r.share) })}
            figure={formatNumber(r.open)}
            action={(
              <span className="inline-flex items-center gap-1.5 text-[0.8125rem]">
                <Link to={`/leads?assigned_to=${r.user.id}&stalled=1`} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5" title={t('capacity.stalled')} data-testid={`capacity-stalled-${r.user.id}`}>{t('capacity.stalledShort')} {formatNumber(r.stalled)}</Link>
                <Link to={`/leads?assigned_to=${r.user.id}&overdue=1`} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5" title={t('capacity.overdue')} data-testid={`capacity-overdue-${r.user.id}`}>{t('capacity.overdueShort')} {formatNumber(r.overdue)}</Link>
              </span>
            )}
          />
        ))}
      </CompactList>
    </Card>
  )
}
