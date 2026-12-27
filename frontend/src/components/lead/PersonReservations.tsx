import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { fetchLeadReservations } from '@/features/leads'
import { formatDate } from '@/lib/format'

/**
 * This customer's reservations, every one of them: the header number is the length of the list under it, and the list is
 * the same rows the reservations board holds for this customer. Absent when there are none.
 */
export function PersonReservations({ leadId }: { leadId: string }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery({ queryKey: ['lead-reservations', leadId], queryFn: () => fetchLeadReservations(leadId), staleTime: 60_000 })

  if (!data || data.length === 0) return null

  return (
    <Card data-testid="person-reservations">
      <CardBody className="space-y-2">
        <h3 className="text-[1rem] font-bold">{t('personReservations.title', { count: data.length })}</h3>
        <ul className="space-y-1.5">
          {data.map((r) => (
            <li key={r.id} className="flex min-w-0 items-center gap-2 rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2" data-testid="person-reservation">
              <span className="min-w-0 flex-1">
                <span className="block truncate text-[0.9375rem] font-semibold">{r.property?.title ?? r.project?.name ?? '—'}</span>
                <span className="block text-[0.8125rem] text-[var(--color-ink-muted)]">{r.expires_at ? formatDate(r.expires_at, i18n.language) : '—'}</span>
              </span>
              <span className="shrink-0 rounded-full bg-[var(--color-surface)] px-2.5 py-0.5 text-[0.8125rem] font-semibold">{t(`personReservations.status.${r.status}`, { defaultValue: r.status })}</span>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  )
}
