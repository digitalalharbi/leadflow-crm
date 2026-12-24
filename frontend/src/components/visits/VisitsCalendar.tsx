import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { VisitCard } from '@/components/visits/VisitCard'
import { VisitConflictNotice } from '@/components/visits/VisitConflictNotice'
import { assignVisit, fetchVisitsCalendar, fetchVisitsRange, visitConflictsOf, type CalendarVisit, type Visit, type VisitConflict, type VisitStatus } from '@/features/visits'
import { cn } from '@/lib/cn'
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

export type CalendarView = 'day' | 'week' | 'month'

/** The weeks that cover a month, Sunday first, each seven days: the grid the month view draws. */
export function monthGrid(date: Date): Date[][] {
  const first = new Date(date.getFullYear(), date.getMonth(), 1)
  const last = new Date(date.getFullYear(), date.getMonth() + 1, 0)
  const weeks: Date[][] = []

  for (let start = new Date(first.getFullYear(), first.getMonth(), 1 - first.getDay()); start <= last; start = new Date(start.getFullYear(), start.getMonth(), start.getDate() + 7)) {
    weeks.push(Array.from({ length: 7 }, (_, i) => new Date(start.getFullYear(), start.getMonth(), start.getDate() + i)))
  }

  return weeks
}

/** Visits counted per local day and status: what a month cell shows as chips. */
export function countByDay(visits: CalendarVisit[]): Map<string, Partial<Record<VisitStatus, number>>> {
  const out = new Map<string, Partial<Record<VisitStatus, number>>>()

  for (const v of visits) {
    if (!v.at) continue
    const key = iso(new Date(v.at))
    const day = out.get(key) ?? {}
    day[v.status] = (day[v.status] ?? 0) + 1
    out.set(key, day)
  }

  return out
}

const CHIP_TONE: Partial<Record<VisitStatus, string>> = {
  confirmed: 'bg-[var(--brand)] text-[var(--brand-ink)]', rescheduled: 'bg-[var(--color-info-soft)] text-[var(--color-info)]', requested: 'bg-[var(--color-warning-soft)] text-[var(--color-warning)]',
  completed: 'bg-[var(--color-success-soft)] text-[var(--color-success)]', no_show: 'bg-[var(--color-danger-soft)] text-[var(--color-danger)]',
}
const CHIP_ORDER: VisitStatus[] = ['confirmed', 'rescheduled', 'requested', 'completed', 'no_show']

/**
 * The visits of one day, one week or one month. Day and week list the visits a day at a time, stacked so a phone never
 * scrolls sideways; the month draws each day as a cell with a chip per status, and a press on a day opens it. A person's
 * chip narrows the window to their diary and shows how many visits each person holds; a manager can hand a visit to
 * someone else, and a busy diary answers with what it collides with instead of silently double-booking.
 */
export function VisitsCalendar() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const manager = can.seeAllLeads(user)

  const [anchor, setAnchor] = useState(() => new Date())
  const [view, setView] = useState<CalendarView>('week')
  const [rep, setRep] = useState('')
  const [blocked, setBlocked] = useState<{ visit: string; rep: string; conflicts: VisitConflict[] } | null>(null)
  const weeks = useMemo(() => monthGrid(anchor), [anchor])
  const days = useMemo(() => (view === 'day' ? [anchor] : weekOf(anchor)), [anchor, view])
  const from = iso((view === 'month' ? weeks[0]?.[0] : days[0]) as Date)
  const to = iso((view === 'month' ? weeks[weeks.length - 1]?.[6] : days[days.length - 1]) as Date)

  // Day and week read the full visits; the month reads thin rows, so a busy month stays one cheap request.
  const week = useQuery({ queryKey: ['visits', 'week', from, to, rep], queryFn: () => fetchVisitsRange(from, to, rep), enabled: view !== 'month' })
  const month = useQuery({ queryKey: ['visits', 'month', from, to, rep], queryFn: () => fetchVisitsCalendar(from, to, rep), enabled: view === 'month' })
  // The whole window's load per person, whatever chip is chosen.
  const all = useQuery({ queryKey: ['visits', 'week', from, to, ''], queryFn: () => fetchVisitsRange(from, to), enabled: rep !== '' && view !== 'month' })
  const team = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, enabled: manager })

  const loadSource = (rep === '' ? week.data : all.data)?.data ?? []
  const load = new Map<string, number>()
  for (const v of loadSource) if (v.assignee) load.set(v.assignee.id, (load.get(v.assignee.id) ?? 0) + 1)
  const chips = [{ key: '', label: t('visits.calendar.everyone') }, ...(team.data ?? []).map((u) => ({ key: u.id, label: view === 'month' ? u.name : `${u.name} · ${load.get(u.id) ?? 0}` }))]

  const assign = useMutation({
    mutationFn: (p: { visit: string; rep: string; override?: boolean }) => assignVisit(p.visit, p.rep, p.override),
    onSuccess: () => { setBlocked(null); toast(t('visits.calendar.assigned'), 'success'); void queryClient.invalidateQueries({ queryKey: ['visits'] }) },
    onError: (error, p) => {
      const conflicts = visitConflictsOf(error)

      if (conflicts) setBlocked({ visit: p.visit, rep: p.rep, conflicts })
      else toast(translateError(error), 'error')
    },
  })

  const step = (dir: 1 | -1) => setAnchor((a) => view === 'month' ? new Date(a.getFullYear(), a.getMonth() + dir, 1) : new Date(a.getFullYear(), a.getMonth(), a.getDate() + dir * (view === 'day' ? 1 : 7)))
  const byDay = (day: Date) => (week.data?.data ?? []).filter((v) => v.scheduled_at && iso(new Date(v.scheduled_at)) === iso(day))
  const label = new Intl.DateTimeFormat(i18n.language, { weekday: 'long', day: 'numeric', month: 'short' })
  const monthLabel = new Intl.DateTimeFormat(i18n.language, { month: 'long', year: 'numeric' })
  const active = view === 'month' ? month : week
  const empty = view === 'month' ? (month.data?.visits.length ?? 0) === 0 : (week.data?.data.length ?? 0) === 0

  return (
    <div className="min-w-0 max-w-full space-y-3" data-testid="visits-calendar">
      <div className="flex flex-wrap items-center gap-2">
        <Button size="sm" variant="secondary" icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} aria-label={t('visits.calendar.prev')} onClick={() => step(-1)} data-testid="cal-prev" />
        <span className="t-small min-w-0 flex-1 truncate text-center font-semibold" data-testid="cal-range" dir={view === 'month' ? undefined : 'ltr'}>{view === 'month' ? monthLabel.format(anchor) : view === 'day' ? from : `${from} → ${to}`}</span>
        <Button size="sm" variant="secondary" icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} aria-label={t('visits.calendar.next')} onClick={() => step(1)} data-testid="cal-next" />
        <Button size="sm" variant="ghost" onClick={() => setAnchor(new Date())} data-testid="cal-today">{t('visits.calendar.today')}</Button>
      </div>

      <OptionChips label={t('visits.calendar.view')} testId="cal-view" value={view} onChange={(k) => setView(k as CalendarView)} options={(['day', 'week', 'month'] as const).map((k) => ({ key: k, label: t(`visits.calendar.${k}`) }))} />

      {manager && chips.length > 1 && <OptionChips label={t('visits.calendar.person')} options={chips} value={rep} onChange={setRep} testId="cal-people" />}

      {active.isLoading ? <Skeleton className="h-40" /> : active.isError ? <ErrorState onRetry={() => void active.refetch()} /> : view === 'month' ? (
        <MonthGrid weeks={weeks} anchor={anchor} counts={countByDay(month.data?.visits ?? [])} empty={empty} onOpen={(day) => { setAnchor(day); setView('day') }} />
      ) : empty ? (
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

/** Seven columns that always fit the screen: each day is a cell with its number and one chip per status that has visits. */
function MonthGrid({ weeks, anchor, counts, empty, onOpen }: { weeks: Date[][]; anchor: Date; counts: Map<string, Partial<Record<VisitStatus, number>>>; empty: boolean; onOpen: (day: Date) => void }) {
  const { t, i18n } = useTranslation()
  const names = weeks[0]?.map((d) => new Intl.DateTimeFormat(i18n.language, { weekday: 'narrow' }).format(d)) ?? []
  const today = iso(new Date())

  return (
    <div className="space-y-2" data-testid="cal-month">
      <div className="grid w-full min-w-0 grid-cols-7 gap-1 text-center">
        {names.map((n, i) => <span key={i} className="t-caption">{n}</span>)}
        {weeks.flat().map((day) => {
          const key = iso(day)
          const row = counts.get(key)
          const total = row ? Object.values(row).reduce((a, b) => a + (b ?? 0), 0) : 0

          return (
            <button key={key} type="button" onClick={() => onOpen(day)} data-testid={`cal-cell-${key}`} aria-label={`${key} · ${total}`}
              className={cn('pressable flex min-h-14 min-w-0 flex-col items-center gap-0.5 overflow-hidden rounded-lg p-0.5 text-[0.8125rem] sm:p-1', day.getMonth() === anchor.getMonth() ? 'bg-[var(--color-surface)] shadow-[var(--shadow-card)]' : 'opacity-40', key === today && 'ring-2 ring-[var(--brand)]')}>
              <span className="tabular-nums">{day.getDate()}</span>
              <span className="flex min-w-0 max-w-full flex-wrap justify-center gap-0.5">
                {CHIP_ORDER.filter((s) => row?.[s]).map((s) => (
                  <span key={s} title={t(`visits.status.${s}`, { defaultValue: s })} data-testid={`cal-chip-${key}-${s}`} className={cn('min-w-4 rounded-full px-0.5 text-center text-[0.6875rem] font-bold tabular-nums sm:px-1', CHIP_TONE[s])}>{row?.[s]}</span>
                ))}
              </span>
            </button>
          )
        })}
      </div>
      {empty && <EmptyState title={t('visits.calendar.empty')} body="" />}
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
