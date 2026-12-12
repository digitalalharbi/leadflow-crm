import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { Card, CardBody, CardHeader } from '@/components/ui'

interface Run {
  id: number
  provider: string | null
  name: string | null
  created: number
  duplicates: number
  failed: number
  error: string | null
  ran_at: string
}

/** The pulls that brought something or failed. Nothing to show means nothing is drawn. */
export function SyncHistory() {
  const { t } = useTranslation()
  const { data } = useQuery({ queryKey: ['sync-runs'], queryFn: () => apiGet<{ runs: Run[] }>('/integrations/sync-runs') })
  const runs = data?.runs ?? []

  if (runs.length === 0) return null

  return (
    <Card data-testid="sync-history">
      <CardHeader title={t('health.history')} />
      <CardBody>
        <ul className="divide-y divide-[var(--color-line)]">
          {runs.map((run) => (
            <li key={run.id} className="flex flex-wrap items-baseline justify-between gap-x-3 py-2 text-sm">
              <span className="font-semibold">{t(`health.name.${run.provider ?? ''}`, { defaultValue: run.name ?? '' })}</span>
              <span className={run.error ? 'min-w-0 flex-1 truncate text-[var(--color-danger)]' : 'min-w-0 flex-1 text-[var(--color-ink-muted)]'}>
                {run.error ?? t('health.run', { created: run.created, duplicates: run.duplicates, failed: run.failed })}
              </span>
              <span className="tabular-nums text-[var(--color-ink-subtle)]">{formatDateTime(run.ran_at)}</span>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  )
}
