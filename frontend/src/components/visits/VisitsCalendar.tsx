import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { VisitCard } from '@/components/visits/VisitCard'
import { VisitConflictNotice } from '@/components/visits/VisitConflictNotice'
import { assignVisit, fetchVisitsRange, visitConflictsOf, type Visit, type VisitConflict } from '@/features/visits'
import { fetchAssignableUsers } from '@/features/leads'
import { useApiError } from '@/hooks/useApiError'
import { useAuth, can } from '@/stores/auth'
import { useUi } from '@/stores/ui'

const DAY = 86_400_000
const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

/** The week a date falls in, starting on Sunday. */
export function weekOf(date: Date): Date[] {
  const start = new Date(date.getFullYear(), date.getMonth(), date.getDate() - date.getDay())

  return Array.from({ length: 7 }, (_, i) => new Date(start.getTime() + i * DAY + (start.getTimezoneOffset() - new Date(start.getTime() + i * DAY).getTimezoneOffset()) * 60_000))
}

/**
 * The visits of one week, a day at a time, stacked so a phone never scrolls sideways. A person's chip narrows the week to
 * their diary and shows how many visits each person holds; a manager can hand a visit to someone else, and a busy diary
 * answers with what it collides with instead of silently double-booking.
 */
export function VisitsCalendar() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const manager = can.seeAllLeads(user)

  const [anchor, setAnchor] = useState(() => new Date())
  const [rep, setRep] = useState('')
  const [blocked, setBlocked] = useState<{ visit: string; rep: string; conflicts: VisitConflict[] } | null>(null)
  const days = useMemo(() => weekOf(anchor), [anchor])
  const from = iso(days[0] as Date)
  const to = iso(days[6] as Date)

  const week = useQuery({ queryKey: ['visits', 'week', from, to, rep], queryFn: () => fetchVisitsRange(from, to, rep) })
  // The whole week's load per person, whatever chip is chosen.
  const all = useQuery({ queryKey: ['visits', 'week', from, to, ''], queryFn: () => fetchVisitsRange(from, to), enabled: rep !== '' })
  const team = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, enabled: manager })

  const loadSource = (rep === '' ? week.data : all.data)?.data ?? []
  const load = new Map<string, number>()
  for (const v of loadSource) if (v.assignee) load.set(v.assignee.id, (load.get(v.assignee.id) ?? 0) + 1)
  const chips = [{ key: '', label: t('visits.calendar.everyone') }, ...(team.data ?? []).map((u) => ({ key: u.id, label: `${u.name} · ${load.get(u.id) ?? 0}` }))]

  const assign = useMutation({
    mutationFn: (p: { visit: string; rep: string; override?: boolean }) => assignVisit(p.visit, p.rep, p.override),
    onSuccess: () => { setBlocked(null); toast(t('visits.calendar.assigned'), 'success'); void queryClient.invalidateQueries({ queryKey: ['visits'] }) },
    onError: (error, p) => {
      const conflicts = visitConflictsOf(error)

      if (conflicts) setBlocked({ visit: p.visit, rep: p.rep, conflicts })
      else toast(translateError(error), 'error')
    },
  })

  const byDay = (day: Date) => (week.data?.data ?? []).filter((v) => v.scheduled_at && iso(new Date(v.scheduled_at)) === iso(day))
  const label = new Intl.DateTimeFormat(i18n.language, { weekday: 'long', day: 'numeric', month: 'short' })

  return (
    <div className="space-y-3" data-testid="visits-calendar">
      <div className="flex flex-wrap items-center gap-2">
        <Button size="sm" variant="secondary" icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} aria-label={t('visits.calendar.prev')} onClick={() => setAnchor(new Date(anchor.getTime() - 7 * DAY))} data-testid="cal-prev" />
        <span className="t-small min-w-0 flex-1 text-center font-semibold" data-testid="cal-range" dir="ltr">{from} → {to}</span>
        <Button size="sm" variant="secondary" icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} aria-label={t('visits.calendar.next')} onClick={() => setAnchor(new Date(anchor.getTime() + 7 * DAY))} data-testid="cal-next" />
        <Button size="sm" variant="ghost" onClick={() => setAnchor(new Date())} data-testid="cal-today">{t('visits.calendar.today')}</Button>
      </div>

      {manager && chips.length > 1 && <OptionChips label={t('visits.calendar.person')} options={chips} value={rep} onChange={setRep} testId="cal-people" />}

      {week.isLoading ? <Skeleton className="h-40" /> : week.isError ? <ErrorState onRetry={() => void week.refetch()} /> : (week.data?.data.length ?? 0) === 0 ? (
        <EmptyState title={t('visits.calendar.empty')} body="" />
      ) : (
        <div className="space-y-3">
          {days.map((day) => {
            const visits = byDay(day)

            if (visits.length === 0) return null

            return (
              <section key={iso(day)} data-testid={`cal-day-${iso(day)}`}>
                <h3 className="t-card-title mb-1.5 flex items-center gap-2">{label.format(day)}<span className="t-caption tabular-nums">{visits.length}</span></h3>
                <div className="grid gap-2 md:grid-cols-2 xl:grid-cols-3">
                  {visits.map((visit) => (
                    <ul key={visit.id} className="min-w-0 space-y-1.5">
                      <VisitCard visit={visit} />
                      {manager && <li><AssignRow visit={visit} people={team.data ?? []} busy={assign.isPending} onPick={(who) => assign.mutate({ visit: visit.id, rep: who })} /></li>}
                      {blocked?.visit === visit.id && (
                        <li><VisitConflictNotice conflicts={blocked.conflicts} busy={assign.isPending} onOverride={() => assign.mutate({ visit: blocked.visit, rep: blocked.rep, override: true })} /></li>
                      )}
                    </ul>
                  ))}
                </div>
              </section>
            )
          })}
        </div>
      )}
    </div>
  )
}

function AssignRow({ visit, people, busy, onPick }: { visit: Visit; people: { id: string; name: string }[]; busy: boolean; onPick: (id: string) => void }) {
  const { t } = useTranslation()

  if (people.length < 2 || !['requested', 'confirmed', 'rescheduled'].includes(visit.status)) return null

  return (
    <div className={busy ? 'pointer-events-none opacity-60' : undefined}>
      <OptionChips label={t('visits.calendar.assign')} options={people.map((p) => ({ key: p.id, label: p.name }))} value={visit.assignee?.id ?? ''} onChange={onPick} testId={`assign-${visit.id}`} />
    </div>
  )
}
