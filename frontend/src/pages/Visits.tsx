import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { can, useAuth } from '@/stores/auth'
import { EmptyState, ErrorState, PageHeader, Pagination, Skeleton } from '@/components/ui'
import { VisitsBoard, type VisitsArea } from '@/components/visits/VisitsBoard'
import { VisitCard } from '@/components/visits/VisitCard'
import { VisitsCalendar } from '@/components/visits/VisitsCalendar'
import { ReservationCard } from '@/components/visits/ReservationCard'
import { fetchReservations, fetchVisits, VISIT_BUCKETS, type VisitBucket } from '@/features/visits'

/**
 * Visits and reservations: the two steps between "interested" and "sold".
 *
 * A visit is asked for, confirmed, moved, done or missed — and once done it needs a result. A
 * reservation holds a unit until it is confirmed, sold, cancelled or lapses. The lists are the
 * work: what is waiting for a time, what happened and nobody said how it went, who did not come.
 */
export function VisitsPage() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const [area, setArea] = useState<VisitsArea>('visits')
  const [bucket, setBucket] = useState<VisitBucket>('requested')
  const [page, setPage] = useState(1)

  const visits = useQuery({ queryKey: ['visits', bucket, page], queryFn: () => fetchVisits(bucket, page), enabled: area === 'visits' })
  const reservations = useQuery({ queryKey: ['reservations', 'open', page], queryFn: () => fetchReservations('open', page), enabled: area === 'reservations' })
  // The counts on the chips: one cheap request each, the first page only.
  const counts = useQuery({
    queryKey: ['visits', 'counts'],
    queryFn: async () => Object.fromEntries(await Promise.all(VISIT_BUCKETS.map(async (b) => [b, (await fetchVisits(b, 1)).meta?.total ?? 0]))) as Record<VisitBucket, number>,
    refetchInterval: 60_000,
  })

  const holdCount = useQuery({ queryKey: ['reservations', 'open', 'count'], queryFn: async () => (await fetchReservations('open', 1)).meta?.total ?? 0, refetchInterval: 60_000, enabled: can.has(user, 'reservations.view') })

  const active = area === 'reservations' ? reservations : visits

  return (
    <>
      <PageHeader title={t('visits.title')} subtitle={t('visits.subtitle')} />

      <VisitsBoard
        area={area}
        bucket={bucket}
        counts={counts.data}
        holds={holdCount.data}
        onPick={(next, nextBucket) => { setArea(next); if (nextBucket) setBucket(nextBucket); setPage(1) }}
      />

      <div className="mt-3 space-y-3">
        {area === 'calendar' ? <VisitsCalendar /> : active.isLoading ? (
          <Skeleton className="h-40" />
        ) : active.isError ? (
          <ErrorState onRetry={() => void active.refetch()} />
        ) : (active.data?.data.length ?? 0) === 0 ? (
          <EmptyState title={t(area === 'visits' ? `visits.empty.${bucket}` : 'visits.empty.reservations')} body="" />
        ) : (
          <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3" data-testid={area === 'visits' ? 'visit-list' : 'reservation-list'}>
            {area === 'visits'
              ? visits.data?.data.map((visit) => <VisitCard key={visit.id} visit={visit} />)
              : reservations.data?.data.map((reservation) => <ReservationCard key={reservation.id} reservation={reservation} />)}
          </ul>
        )}

        {area !== 'calendar' && active.data?.meta && <Pagination meta={active.data.meta} onPageChange={setPage} />}
      </div>
    </>
  )
}
