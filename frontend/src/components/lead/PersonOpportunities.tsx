import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { StatusBadge } from '@/components/ui/Badge'
import { fetchPersonOpportunities } from '@/features/leads'
import { formatDate } from '@/lib/format'

/**
 * The same person in other projects: each is an opportunity of its own with its own stage. Listed so a rep sees that the
 * person is already being worked elsewhere before calling. Absent when there are none, or when the viewer may open none.
 */
export function PersonOpportunities({ leadId }: { leadId: string }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery({ queryKey: ['lead-person-opportunities', leadId], queryFn: () => fetchPersonOpportunities(leadId), staleTime: 60_000 })

  if (!data || data.length === 0) return null

  return (
    <Card data-testid="person-opportunities">
      <CardBody className="space-y-2">
        <h3 className="text-[1rem] font-bold">{t('personOpportunities.title', { count: (data as { total?: number }).total ?? data.length })}</h3>
        <ul className="space-y-1.5">
          {data.map((o) => (
            <li key={o.id}>
              <Link to={`/leads/${o.id}`} className="flex min-w-0 items-center gap-2 rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2" data-testid="person-opportunity">
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-[0.9375rem] font-semibold" title={o.project ?? ''}>{o.project ?? t('personOpportunities.noProject')}</span>
                  <span className="block text-[0.8125rem] text-[var(--color-ink-muted)]">{o.created_at ? formatDate(o.created_at, i18n.language) : '—'}</span>
                </span>
                {o.status && <StatusBadge status={o.status} />}
              </Link>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  )
}
