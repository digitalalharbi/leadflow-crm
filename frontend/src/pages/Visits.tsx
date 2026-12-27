import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { CompactList } from '@/components/ui/CompactRow'
import { Button, EmptyState, ErrorState, PageHeader, Pagination, Skeleton } from '@/components/ui'
import { VisitsNow } from '@/components/visits/VisitsNow'
import { VisitsBoard, type VisitsArea } from '@/components/visits/VisitsBoard'
import { VisitCard } from '@/components/visits/VisitCard'
import { VisitsCalendar } from '@/components/visits/VisitsCalendar'
import { ReservationCard } from '@/components/visits/ReservationCard'
import { can, useAuth } from '@/stores/auth'
import { fetchReservations, fetchVisits, fetchVisitsSummary, VISIT_BUCKETS, type VisitBucket } from '@/features/visits'

/**
 * Visits and reservations: the two steps between "interested" and "sold".
 *
 * A visit is asked for, confirmed, moved, done or missed — and once done it needs a result. A
 * reservation holds a unit until it is confirmed, sold, cancelled or lapses. The lists are the
 * work: what is waiting for a time, what happened and nobody said how it went, who did not come.
 */
const PHONE_ROWS = 2

export function VisitsPage() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  // The two lists are two permissions on the server: ask only for the one this role holds.
  const canVisits = can.has(user, 'visits.view')
  const canHolds = can.has(user, 'reservations.view')
  const [area, setArea] = useState<VisitsArea>(canVisits ? 'visits' : 'reservations')
  // The home card links here with `?bucket=needs_result`: the list opens on the bucket the count came from.
  const [params] = useSearchParams()
  const [bucket, setBucket] = useState<VisitBucket>(VISIT_BUCKETS.find((b) => b === params.get('bucket')) ?? 'requested')
  const [page, setPage] = useState(1)
  const [allRows, setAllRows] = useState(false)

  const visits = useQuery({ queryKey: ['visits', bucket, page], queryFn: () => fetchVisits(bucket, page), enabled: canVisits && area === 'visits' })
  const reservations = useQuery({ queryKey: ['reservations', 'open', page], queryFn: () => fetchReservations('open', page), enabled: canHolds && area === 'reservations' })
  // Counted on the server over every visit this person may see: the chips, the funnel and the people who wait.
  const summary = useQuery({ queryKey: ['visits', 'summary'], queryFn: fetchVisitsSummary, refetchInterval: 60_000, enabled: canVisits })
  const counts = { data: summary.data?.buckets }

  // Older answers without `holds` fall back to the list's own total.
  const holdCount = useQuery({ queryKey: ['reservations', 'open', 'count'], queryFn: async () => (await fetchReservations('open', 1)).meta?.total ?? 0, refetchInterval: 60_000, enabled: canHolds && !summary.data?.holds })
  const holdsOpen = summary.data?.holds?.open ?? holdCount.data

  const active = area === 'reservations' ? reservations : visits

  return (
    <>
      <PageHeader title={t('visits.title')} subtitle={t('visits.subtitle')} />

      <VisitsBoard
        area={area}
        bucket={bucket}
        counts={counts.data}
        holds={holdsOpen}
        canVisits={canVisits}
        canHolds={canHolds}
        onPick={(next, nextBucket) => { setArea(next); if (nextBucket) setBucket(nextBucket); setPage(1) }}
      />

      {canVisits && <VisitsNow summary={summary.data} onPick={(b) => { setArea('visits'); setBucket(b); setPage(1) }} onHolds={() => { setArea('reservations'); setPage(1) }} />}

      <div className="mt-3 space-y-3">
        {area === 'calendar' ? <VisitsCalendar /> : active.isLoading ? (
          <Skeleton className="h-40" />
        ) : active.isError ? (
          <ErrorState onRetry={() => void active.refetch()} />
        ) : (active.data?.data.length ?? 0) === 0 ? (
          <EmptyState title={t(area === 'visits' ? `visits.empty.${bucket}` : 'visits.empty.reservations')} body="" />
        ) : (
          <CompactList testId={area === 'visits' ? 'visit-list' : 'reservation-list'}>
            {area === 'visits'
              ? visits.data?.data.map((visit, index) => <VisitCard key={visit.id} visit={visit} className={!allRows && index >= PHONE_ROWS ? 'max-sm:hidden' : undefined} />)
              : reservations.data?.data.map((reservation, index) => <ReservationCard key={reservation.id} reservation={reservation} className={!allRows && index >= PHONE_ROWS ? 'max-sm:hidden' : undefined} />)}
          </CompactList>
        )}

        {area !== 'calendar' && !allRows && (active.data?.data.length ?? 0) > PHONE_ROWS && (
          <Button variant="ghost" className="w-full sm:hidden" onClick={() => setAllRows(true)} data-testid="visits-rows-more">{t('boards.more', { count: (active.data?.data.length ?? 0) - PHONE_ROWS })}</Button>
        )}

        {area !== 'calendar' && active.data?.meta && <Pagination meta={active.data.meta} onPageChange={setPage} />}
      </div>
    </>
  )
}
