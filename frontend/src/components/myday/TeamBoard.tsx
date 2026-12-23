import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, Hourglass, MessagesSquare } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { cn } from '@/lib/cn'
import { fetchTeamDay, teamLink, type TeamHealth, type TeamRep } from '@/features/myDay'
import { useApiError } from '@/hooks/useApiError'

const HEALTH: Record<TeamHealth, string> = {
  ok: 'var(--color-success)',
  watch: 'var(--color-warning)',
  late: 'var(--color-danger)',
}

/** A number that opens the list it counted. A zero is shown as a zero, because the server really did count none. */
function Metric({ repId, metric, value, Icon, label, hot }: { repId: string; metric: 'late' | 'no_touch' | 'waiting'; value: number; Icon: typeof AlertTriangle; label: string; hot: boolean }) {
  return (
    <Link
      to={teamLink(repId, metric)}
      title={label}
      aria-label={`${label}: ${value}`}
      data-testid={`team-${metric}-${repId}`}
      className={cn('pressable flex min-w-0 flex-1 items-center justify-center gap-1.5 rounded-xl px-2 py-1.5 tabular-nums', value > 0 && hot ? 'bg-[var(--color-danger)]/10 text-[var(--color-danger)]' : value > 0 ? 'bg-[var(--color-warning)]/12' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
    >
      <Icon className="size-4 shrink-0" aria-hidden />
      <span className="text-[1rem] font-semibold">{value}</span>
    </Link>
  )
}

function RepRow({ rep }: { rep: TeamRep }) {
  const { t } = useTranslation()
  const share = rep.open > 0 ? Math.min(100, Math.round(((rep.late + rep.waiting) / rep.open) * 100)) : 0

  return (
    <div data-testid={`team-rep-${rep.id}`} data-health={rep.health} className="flex flex-col gap-2 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-3 sm:flex-row sm:items-center">
      <div className="flex min-w-0 items-center gap-2.5 sm:w-56">
        <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ background: HEALTH[rep.health] }} title={t(`myDay.team.health.${rep.health}`)} />
        <div className="min-w-0 flex-1">
          <Link to={teamLink(rep.id, 'open')} title={rep.name} className="t-small block truncate font-semibold hover:underline" data-testid={`team-open-${rep.id}`}>{rep.name}</Link>
          <p className="t-caption tabular-nums">{t('myDay.team.open', { count: rep.open })}</p>
        </div>
      </div>
      <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-[var(--color-chrome-fill)] sm:max-w-40" aria-hidden>
        <div className="h-full rounded-full" style={{ width: `${share}%`, background: HEALTH[rep.health] }} />
      </div>
      <div className="flex gap-1.5 sm:w-72">
        <Metric repId={rep.id} metric="late" value={rep.late} Icon={AlertTriangle} label={t('myDay.team.late')} hot />
        <Metric repId={rep.id} metric="no_touch" value={rep.no_touch} Icon={Hourglass} label={t('myDay.team.noTouch')} hot={false} />
        <Metric repId={rep.id} metric="waiting" value={rep.waiting} Icon={MessagesSquare} label={t('myDay.team.waiting')} hot={false} />
      </div>
    </div>
  )
}

/** The same board for everyone a manager looks after: who is late, who has not touched a lead, who has customers waiting. */
export function TeamBoard() {
  const { t } = useTranslation()
  const translateError = useApiError()
  const { data, isLoading, isError, error, refetch } = useQuery({ queryKey: ['my-day-team'], queryFn: fetchTeamDay, refetchInterval: 60_000 })

  if (isLoading) return <Skeleton className="h-48 w-full" />
  if (isError) return <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
  if (!data || data.reps.length === 0) return <EmptyState title={t('myDay.team.empty')} />

  return (
    <div className="space-y-2" data-testid="team-board">
      <div className="flex flex-wrap items-center gap-1.5 text-[0.875rem]" data-testid="team-totals">
        {([['late', data.totals.late], ['no_touch', data.totals.no_touch], ['waiting', data.totals.waiting]] as const).map(([key, value]) => (
          <span key={key} className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 font-medium tabular-nums">{t(`myDay.team.${key === 'no_touch' ? 'noTouch' : key}`)} <b>{value}</b></span>
        ))}
        <Link to="/leads?unassigned=true" className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 font-medium tabular-nums" data-testid="team-unassigned">{t('myDay.team.unassigned')} <b>{data.unassigned}</b></Link>
      </div>
      {data.reps.map((rep) => <RepRow key={rep.id} rep={rep} />)}
    </div>
  )
}
