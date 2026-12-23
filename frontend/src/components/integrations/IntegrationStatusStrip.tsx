import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, Clock, Plug } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody } from '@/components/ui'
import { apiGet } from '@/lib/api'
import { integrationHealthQuery } from '@/features/integrationState'
import { formatLastSeen } from '@/lib/format'
import type { HealthRow } from '@/components/integrations/IntegrationGrid'

/** The same cached read the grid uses, typed with everything the server sends. */
export function useHealthRows() {
  return useQuery({
    ...integrationHealthQuery,
    queryFn: () => apiGet<{ integrations: HealthRow[] }>('/integrations/health', undefined, { timeout: 12_000 }),
  })
}

/** A source needs attention when it says it must be reconnected or its last call failed. */
export const needsAttention = (row: HealthRow) => Boolean(row.needs_reconnect || row.last_error)

/**
 * Four numbers above every tab: how many sources are set up, how many are
 * proven, when anything last synced, and which ones need a person. The last one
 * names the sources and opens the first one's fix, so the strip is never just a
 * warning.
 */
export function IntegrationStatusStrip({ onFix }: { onFix: (key: string) => void }) {
  const { t, i18n } = useTranslation()
  const { data } = useHealthRows()

  if (!data) return null

  const rows = data.integrations
  const configured = rows.filter((row) => row.state !== 'not_configured').length
  const proven = rows.filter((row) => row.state === 'live_verified' || row.state === 'production_verified').length
  const lastSync = rows.map((row) => row.last_sync_at).filter(Boolean).toSorted().at(-1) ?? null
  const attention = rows.filter(needsAttention)

  return (
    <Card className="mb-3" data-testid="integrations-status-strip">
      <CardBody className="flex flex-wrap items-center gap-x-6 gap-y-2 py-3">
        <Stat icon={<Plug className="size-4" />} label={t('integrations.hub.strip.connected')} value={`${configured}/${rows.length}`} testId="strip-connected" />
        <Stat icon={<CheckCircle2 className="size-4" />} label={t('integrations.hub.strip.proven')} value={String(proven)} testId="strip-proven" />
        <Stat
          icon={<Clock className="size-4" />}
          label={t('integrations.hub.strip.lastSync')}
          value={lastSync ? formatLastSeen(lastSync, i18n.language) : t('health.never')}
          testId="strip-last-sync"
        />
        <div className="flex min-w-0 flex-1 flex-wrap items-center justify-end gap-2" data-testid="strip-attention">
          {attention.length === 0 ? (
            <span className="t-small text-[var(--color-success)]">{t('integrations.hub.strip.allGood')}</span>
          ) : (
            <>
              <span className="t-small flex items-center gap-1.5 font-medium text-[var(--color-danger)]">
                <AlertTriangle className="size-4" aria-hidden />
                {t('integrations.hub.strip.attention', { n: attention.length })}
              </span>
              {attention.slice(0, 3).map((row) => (
                <Button key={row.key} size="sm" variant="outline" onClick={() => onFix(row.key)} data-testid={`strip-fix-${row.key}`}>
                  {t(`health.name.${row.key}`, { defaultValue: row.key })}
                </Button>
              ))}
            </>
          )}
        </div>
      </CardBody>
    </Card>
  )
}

function Stat({ icon, label, value, testId }: { icon: React.ReactNode; label: string; value: string; testId: string }) {
  return (
    <div className="flex items-center gap-2" data-testid={testId}>
      <span className="text-[var(--color-ink-muted)]" aria-hidden>{icon}</span>
      <span className="t-caption">{label}</span>
      <span className="text-[1.0625rem] font-semibold tabular-nums">{value}</span>
    </div>
  )
}
