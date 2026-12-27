import { useQuery } from '@tanstack/react-query'
import { CalendarDays } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Card } from '@/components/ui'
import { fetchLeadPeriods } from '@/features/periods'
import { formatNumber } from '@/lib/formatNumber'
import { can, useAuth } from '@/stores/auth'
import { isExternal } from '@/lib/permissions'

/**
 * Leads by arrival day in one strip: today, yesterday, 7 days, 30 days, since the first lead. Each is a link to the list it counts
 * (the server counts it from that list's query, in the workspace's own day); with no first lead, "since" shows a dash, never 0.
 */
export function PeriodStrip() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const allowed = !isExternal(user) && can.viewReports(user)
  const periods = useQuery({ queryKey: ['lead-periods'], queryFn: fetchLeadPeriods, enabled: allowed })

  if (!allowed || !periods.data) return null

  return (
    <Card className="mb-4 flex flex-wrap items-center gap-x-2 gap-y-1 px-3 py-2" data-testid="lead-periods">
      <span className="flex items-center gap-1.5 text-[0.9375rem] font-semibold"><CalendarDays className="size-4 text-[var(--brand)]" aria-hidden />{t('leadPeriods.title')}</span>
      <div className="grid min-w-0 flex-1 grid-cols-5 gap-1">
        {periods.data.map((p) => {
          const body = (
            <>
              <span className="block text-[1rem] font-bold tabular-nums" dir="ltr">{p.count === null ? '—' : formatNumber(p.count)}</span>
              <span className="block truncate text-[0.75rem] text-[var(--color-ink-muted)]" title={t(`leadPeriods.${p.key}`)}>{t(`leadPeriods.${p.key}`)}</span>
            </>
          )

          return p.href
            ? <Link key={p.key} to={p.href} data-testid={`period-${p.key}`} className="pressable min-w-0 rounded-lg px-1.5 py-1 text-center hover:bg-[var(--color-chrome-fill)]">{body}</Link>
            : <span key={p.key} data-testid={`period-${p.key}`} className="min-w-0 px-1.5 py-1 text-center">{body}</span>
        })}
      </div>
    </Card>
  )
}
