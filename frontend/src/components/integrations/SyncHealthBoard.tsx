import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, ArrowLeft, Clock, Info, Link2, PackageCheck, ShieldAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { CatchUpPanel } from '@/components/integrations/CatchUpPanel'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { CONNECTION_TONE, DELIVERY_TONE, runSegments, syncHealthQuery, SYNC_TONE, type SyncSource } from '@/features/syncHealth'
import { formatClock, formatElapsed, formatLastSeen, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

const SEGMENT_TONE = {
  created: 'var(--color-success)',
  updated: 'var(--color-info)',
  deduped: 'var(--color-ink-subtle)',
  failed: 'var(--color-danger)',
} as const

/**
 * Where every lead source stands: the last read and what it did, the next read, and the recent runs as bars.
 * A source never read says "—", never a row of zeros.
 */
export function SyncHealthBoard() {
  const { t } = useTranslation()
  const { data } = useQuery(syncHealthQuery)
  const sources = data?.sources ?? []

  if (sources.length === 0) return null

  return (
    <section className="space-y-2" data-testid="sync-health-board" aria-label={t('health.board.title')}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="t-h3">{t('health.board.title')}</h3>
        <div className="t-small flex items-center gap-3 text-[var(--color-ink-muted)]" data-testid="sync-health-totals">
          <span className="flex items-center gap-1.5"><Dot tone={SYNC_TONE.ok} />{formatNumber(data?.totals.healthy ?? 0)}</span>
          <span className="flex items-center gap-1.5"><Dot tone={SYNC_TONE.failing} />{formatNumber(data?.totals.attention ?? 0)}</span>
          <span className="flex items-center gap-1.5"><Dot tone={SYNC_TONE.awaiting} />{formatNumber(data?.totals.awaiting ?? 0)}</span>
        </div>
      </div>
      <div className="grid gap-3 [grid-template-columns:repeat(auto-fit,minmax(min(16rem,100%),1fr))]">
        {sources.map((source) => (
          <SourceHealth key={source.id} source={source} />
        ))}
      </div>
    </section>
  )
}

function Dot({ tone }: { tone: string }) {
  return <span className="inline-block size-2 rounded-full" style={{ background: tone }} aria-hidden />
}

/** Two separate answers: the link (and why it fails) and the leads (and why they stop), plus refused deliveries. */
function TruthChips({ source }: { source: SyncSource }) {
  const { t } = useTranslation()
  const { connection, delivery, signature_rejections: rejected } = source
  if (!connection || !delivery) return null
  const connectionWhy = connection.reason ? t(`health.board.connection.why.${connection.reason}`) : t(`health.board.connection.${connection.status}`)
  const deliveryWhy = delivery.reason ? t(`health.board.delivery.why.${delivery.reason}`) : t(`health.board.delivery.${delivery.status}`)

  return (
    <div className="flex flex-wrap items-center gap-1.5" data-testid="sync-health-truth">
      <span
        className="t-small flex items-center gap-1 rounded-full border border-[var(--color-line)] px-2 py-0.5"
        style={{ color: CONNECTION_TONE[connection.status] }}
        title={connectionWhy}
        data-testid="sync-health-connection"
        data-status={connection.status}
      >
        <Link2 className="size-3.5" aria-hidden />
        {t(`health.board.connection.${connection.status}`)}
      </span>
      <span
        className="t-small flex items-center gap-1 rounded-full border border-[var(--color-line)] px-2 py-0.5"
        style={{ color: DELIVERY_TONE[delivery.status] }}
        title={deliveryWhy}
        data-testid="sync-health-delivery"
        data-status={delivery.status}
      >
        <PackageCheck className="size-3.5" aria-hidden />
        {t(`health.board.delivery.${delivery.status}`)}
      </span>
      {rejected && rejected.count > 0 && (
        <span
          className="t-small flex items-center gap-1 rounded-full px-2 py-0.5 text-[var(--color-danger)]"
          title={t('health.board.rejected', { n: rejected.count })}
          data-testid="sync-health-rejected"
        >
          <ShieldAlert className="size-3.5" aria-hidden />
          {formatNumber(rejected.count)}
        </span>
      )}
    </div>
  )
}

function SourceHealth({ source }: { source: SyncSource }) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const tone = SYNC_TONE[source.state]
  const run = source.last_run
  const segments = runSegments(run)
  const peak = Math.max(1, ...source.trend.map((point) => point.created + point.failed))
  const label = t(`health.name.${source.provider}`, { defaultValue: source.name ?? source.provider })

  return (
    <Card className="overflow-hidden" data-testid={`sync-health-${source.provider}`} data-state={source.state}>
      <span className="block h-1" style={{ background: tone }} aria-hidden />
      <CardBody className="space-y-3 py-3">
        <div className="flex items-center gap-2.5">
          <ProviderMark provider={source.provider} size="sm" />
          <div className="min-w-0 flex-1">
            <p className="truncate font-semibold" title={label}>{label}</p>
            <p className="t-small flex items-center gap-1.5" style={{ color: tone }}>
              <Dot tone={tone} />
              {t(`health.board.state.${source.state}`)}
            </p>
          </div>
          {source.unresolved_rows > 0 && (
            <span
              className="t-small flex items-center gap-1 rounded-full bg-[var(--color-danger-50,transparent)] px-2 py-0.5 text-[var(--color-danger)]"
              title={t('health.board.unresolved', { n: source.unresolved_rows })}
              data-testid="sync-health-unresolved"
            >
              <AlertTriangle className="size-3.5" aria-hidden />
              {formatNumber(source.unresolved_rows)}
            </span>
          )}
        </div>

        <TruthChips source={source} />

        {source.mode === 'pull' ? (
          <>
            <div
              className="flex h-2.5 w-full overflow-hidden rounded-full bg-[var(--color-line)]"
              role="img"
              aria-label={t('health.board.lastRun')}
              data-testid="sync-health-bar"
            >
              {segments.map((segment) => (
                <span
                  key={segment.key}
                  style={{ width: `${segment.pct}%`, background: SEGMENT_TONE[segment.key] }}
                  title={`${t(`health.board.kind.${segment.key}`)}: ${formatNumber(segment.value)}`}
                />
              ))}
            </div>

            <dl className="grid grid-cols-5 gap-1 text-center" data-testid="sync-health-stats">
              {(['fetched', 'created', 'updated', 'deduped', 'failed'] as const).map((key) => (
                <div key={key} className="min-w-0">
                  <dt className="t-small truncate text-[var(--color-ink-subtle)]" title={t(`health.board.kind.${key}`)}>{t(`health.board.kind.${key}`)}</dt>
                  <dd
                    className="font-semibold tabular-nums"
                    style={key in SEGMENT_TONE && run && run[key as keyof typeof SEGMENT_TONE] > 0 ? { color: SEGMENT_TONE[key as keyof typeof SEGMENT_TONE] } : undefined}
                  >
                    {run ? formatNumber(run[key]) : '—'}
                  </dd>
                </div>
              ))}
            </dl>

            <div className="flex items-center gap-2" aria-hidden={source.trend.length === 0}>
              <div className="flex h-8 flex-1 items-end gap-0.5" data-testid="sync-health-trend">
                {source.trend.map((point, index) => (
                  <span
                    key={`${point.ran_at}-${index}`}
                    className="min-h-[3px] flex-1 rounded-sm"
                    style={{
                      height: `${Math.max(8, ((point.created + point.failed) / peak) * 100)}%`,
                      background: point.error || point.failed > 0 ? SEGMENT_TONE.failed : SEGMENT_TONE.created,
                      opacity: point.created + point.failed === 0 && !point.error ? 0.35 : 1,
                    }}
                    title={`${formatLastSeen(point.ran_at, lang)} · +${formatNumber(point.created)}`}
                  />
                ))}
              </div>
            </div>

            <div className="t-small flex items-center justify-between gap-2 text-[var(--color-ink-muted)]" data-testid="sync-health-times">
              <span className="flex min-w-0 items-center gap-1.5" title={t('health.board.last')}>
                <Clock className="size-3.5 shrink-0" aria-hidden />
                <span className="truncate" title={source.last_attempt_at ? `${t('health.board.attempt')}: ${formatLastSeen(source.last_attempt_at, lang)}` : undefined}>
                  {source.last_synced_at ? formatLastSeen(source.last_synced_at, lang) : t('health.never')}
                </span>
              </span>
              <ArrowLeft className="size-3.5 shrink-0 rtl:rotate-0 ltr:rotate-180" aria-hidden />
              <span className="truncate" title={t('health.board.next')}>
                {source.next_run_at ? `${formatClock(source.next_run_at)} · ${formatElapsed(source.next_run_at, lang)}` : '—'}
              </span>
              {run && run.pages > 0 && (
                <span className="flex items-center gap-1 tabular-nums" title={t('health.board.pages', { n: run.pages })}>
                  <Info className="size-3.5" aria-hidden />
                  {formatNumber(run.pages)}
                </span>
              )}
            </div>

            {source.active && <CatchUpPanel integrationId={source.id} provider={source.provider} />}
          </>
        ) : (
          <p className="t-small flex items-center gap-1.5 text-[var(--color-ink-muted)]" data-testid="sync-health-push">
            <Clock className="size-3.5 shrink-0" aria-hidden />
            {source.last_event_at ? formatLastSeen(source.last_event_at, lang) : t('health.never')}
          </p>
        )}

        {source.last_error && (
          <p className={cn('t-small truncate text-[var(--color-danger)]')} title={source.last_error} data-testid="sync-health-error">
            {source.last_error}
          </p>
        )}
      </CardBody>
    </Card>
  )
}
