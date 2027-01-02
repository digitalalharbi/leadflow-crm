import { useEffect, useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Flag, ListChecks, PartyPopper, Play, Shuffle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, EmptyState, ErrorState, PageHeader, Skeleton } from '@/components/ui'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { LastUpdated } from '@/components/ui/LastUpdated'
import { DayRow } from '@/components/myday/DayRow'
import { CompactList } from '@/components/ui/CompactRow'
import { DayHero } from '@/components/myday/DayHero'
import { DayRisk } from '@/components/myday/DayRisk'
import { TeamDecisions } from '@/components/myday/TeamDecisions'
import { AppointmentDialog } from '@/components/lead/AppointmentDialog'
import { OutcomeSheet } from '@/components/myday/OutcomeSheet'
import { SnoozeSheet } from '@/components/myday/SnoozeSheet'
import { TeamBoard } from '@/components/myday/TeamBoard'
import { claimLead, distributeUnassigned, fetchMyDay, fetchTeamDay, type DayFilters, type DayItem, type DayKind, type SnoozeReason } from '@/features/myDay'
import { logContact, recordOutcome } from '@/features/work'
import { apiPatch } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

/**
 * «يومي» — everything a person owes today as one queue.
 *
 * First contacts racing their clock, customers waiting for an answer, today's visits, promises that slipped and
 * promises due today: one row per lead, most urgent first, with the phone, WhatsApp, the result sheet and the
 * snooze one tap away. For those who see every lead the same board turns into the team's queue health.
 */
export function MyDayPage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const user = useAuth((s) => s.user)
  // The server decides (a rep reading the team board is refused); this only decides whether to offer it.
  const isManager = Boolean(user && user.role !== 'sales' && !user.partner)

  const [view, setView] = useState<'mine' | 'team'>('mine')
  const [kind, setKind] = useState<'' | DayKind>('')
  const [sheet, setSheet] = useState<DayItem | null>(null)
  const [snoozing, setSnoozing] = useState<DayItem | null>(null)
  const [visiting, setVisiting] = useState<DayItem | null>(null)
  const [project, setProject] = useState('')
  const [owner, setOwner] = useState('')
  const [priority, setPriority] = useState(false)
  const filters: DayFilters = { project, owner, priority }

  // One clock for every countdown on the page.
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), 30_000)

    return () => window.clearInterval(id)
  }, [])

  const { data, isLoading, isError, error, refetch, dataUpdatedAt } = useQuery({ queryKey: ['my-day', project, owner, priority], queryFn: () => fetchMyDay(filters), refetchInterval: 60_000 })

  const refresh = () => {
    for (const key of ['my-day', 'my-day-team', 'work-summary', 'work-next', 'leads', 'my-day-risk', 'follow-up-counts']) void queryClient.invalidateQueries({ queryKey: [key] })
  }

  const done = useMutation({
    mutationFn: (item: DayItem) => recordOutcome({ lead_id: item.id, outcome: 'contacted' }),
    onSuccess: () => { toast(t('work.recorded.contacted'), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const snooze = useMutation({
    mutationFn: ({ item, until, reason }: { item: DayItem; until: string; reason?: SnoozeReason }) =>
      apiPatch(`/follow-ups/${item.follow_up_id}`, reason ? { due_at: until, reason } : { due_at: until }),
    onSuccess: () => { toast(t('myDay.snoozed'), 'success'); setSnoozing(null); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const claim = useMutation({
    mutationFn: (item: DayItem) => claimLead(item.id),
    onSuccess: () => { toast(t('myDay.claimed'), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const distribute = useMutation({
    mutationFn: distributeUnassigned,
    onSuccess: (r) => { toast(t('myDay.distributed', { assigned: r.assigned, left: r.left }), r.assigned > 0 ? 'success' : 'info'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // Only a manager reads the team; its reps are the owners the queue can be narrowed to.
  const { data: team } = useQuery({ queryKey: ['my-day-team'], queryFn: fetchTeamDay, enabled: isManager, staleTime: 60_000 })
  const projects = useMemo(() => {
    const seen = new Map<string, string>()
    for (const i of data?.items ?? []) if (i.project) seen.set(i.project.id, i.project.name)

    return [...seen].map(([key, label]) => ({ key, label }))
  }, [data])

  // Pressing call or WhatsApp is the contact: it starts the record the result sheet then closes.
  const contact = (item: DayItem, channel: 'call' | 'whatsapp') => { void logContact(item.id, { channel }).then(refresh).catch(() => undefined) }

  const items = useMemo(() => (data?.items ?? []).filter((item) => !kind || item.kinds.includes(kind)), [data, kind])

  const header = (
    <PageHeader
      title={t('myDay.title')}
      actions={(
        <div className="flex items-center gap-2">
          <LastUpdated at={dataUpdatedAt || undefined} />
          <Link to="/tasks" data-testid="day-all-tasks" className="pressable hidden h-9 items-center gap-1.5 rounded-full border border-[var(--color-border)] px-3 text-[0.875rem] font-medium sm:inline-flex">
            <ListChecks className="size-4" aria-hidden />{t('myDay.allTasks')}
          </Link>
          <Link to="/work" data-testid="day-start" className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-4 text-[0.875rem] font-semibold text-[var(--brand-ink)]">
            <Play className="size-4" aria-hidden />{t('myDay.start')}
          </Link>
        </div>
      )}
    />
  )

  return (
    <div className="space-y-2.5" data-testid="my-day">
      {header}
      {isManager && (
        <OptionChips label={t('myDay.view')} testId="day-view" value={view} onChange={(v) => setView(v as 'mine' | 'team')}
          options={[{ key: 'mine', label: t('myDay.mine') }, { key: 'team', label: t('myDay.team.title') }]} />
      )}

      {view === 'team' ? <TeamBoard /> : isLoading ? (
        <Skeleton className="h-64 w-full" />
      ) : isError ? (
        <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
      ) : data && (
        <>
          <DayHero board={data} items={items} kind={kind} onKind={setKind} now={now} onCall={contact} />
          <TeamDecisions />
          <DayRisk now={now} onCall={(item, channel) => contact(item as DayItem, channel)} />
          {(projects.length > 1 || project) && (
            <FilterChips label={t('myDay.project')} testId="day-project" value={project} onChange={setProject} allLabel={t('myDay.all')} options={projects} />
          )}
          <div className="flex flex-wrap items-center gap-2">
            <button type="button" aria-pressed={priority} onClick={() => setPriority((v) => !v)} data-testid="day-priority"
              className={`pressable inline-flex h-9 items-center gap-1.5 rounded-full border px-3 text-[0.875rem] font-medium ${priority ? 'border-[var(--color-danger)] text-[var(--color-danger)]' : 'border-[var(--color-border)]'}`}>
              <Flag className="size-4" aria-hidden />{t('myDay.priority')}
            </button>
            {isManager && data.counts.unassigned > 0 && (
              <Button variant="secondary" onClick={() => distribute.mutate()} loading={distribute.isPending} data-testid="day-distribute">
                <Shuffle className="size-4" aria-hidden />{t('myDay.distribute')}
              </Button>
            )}
          </div>
          {isManager && team && team.reps.length > 0 && (
            <FilterChips label={t('myDay.owner')} testId="day-owner" value={owner} onChange={setOwner} allLabel={t('myDay.all')}
              options={team.reps.map((r) => ({ key: r.id, label: r.name }))} />
          )}
          {items.length === 0 ? (
            <Card><CardBody data-testid="day-empty"><EmptyState icon={<PartyPopper className="size-6" aria-hidden />} title={t('myDay.empty.title')} body={t('myDay.empty.body')} /></CardBody></Card>
          ) : (
            <CompactList testId="day-list" label={t('myDay.title')}>
              {items.map((item) => (
                <DayRow key={item.id} item={item} snooze={data.snooze} now={now} busy={done.isPending}
                  onDone={(i) => done.mutate(i)} onOutcome={setSheet} onCall={contact} onVisit={setVisiting}
                  onSnooze={(i, until) => snooze.mutate({ item: i, until })}
                  onClaim={(i) => claim.mutate(i)} onSnoozeWhy={setSnoozing} />
              ))}
            </CompactList>
          )}
          {data.truncated && <p className="t-caption" data-testid="day-truncated">{t('myDay.truncated')}</p>}
          <SnoozeSheet item={snoozing} snooze={data.snooze} busy={snooze.isPending} onClose={() => setSnoozing(null)}
            onSave={(until, reason) => snoozing && snooze.mutate({ item: snoozing, until, reason })} />
          {visiting && (
            <AppointmentDialog leadId={visiting.id} open onClose={() => setVisiting(null)}
              onBooked={() => { toast(t('myDay.visitBooked'), 'success'); setVisiting(null); refresh() }} />
          )}
          <OutcomeSheet item={sheet} snooze={data.snooze} onClose={() => setSheet(null)} />
        </>
      )}
    </div>
  )
}
