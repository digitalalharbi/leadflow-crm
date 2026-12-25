import { Link } from 'react-router-dom'
import { can, useAuth } from '@/stores/auth'
import { useQuery } from '@tanstack/react-query'
import { CheckCircle2, CircleHelp, Copy, Sparkles, Wrench } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FunnelBoard, RankedRingBoard } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { AttributionGapsBoard } from '@/components/quality/AttributionGapsBoard'
import { Button, EmptyState, ErrorState, MetricPill, Skeleton } from '@/components/ui'
import { categoryOfRequest, attributionQuery } from '@/features/integrationCommand'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'

/**
 * Where the leads came from, as one board: the chain from the platform to the accepted lead to a lead we can name a campaign for, then
 * the channels ranked with their confirmed / inferred / unknown split. A channel with no evidence stays unknown and is never forced into
 * a campaign; what the admin can fix is one press away and goes through the same preview-then-apply run as the data-quality page.
 * `duplicates` come from the intake, which counts them where they arrive.
 */
export function AttributionBoard({ days, projectId, duplicates }: { days: number; projectId: string | null; duplicates: number | null }) {
  const user = useAuth((s) => s.user)
  const { t, i18n } = useTranslation()
  const translateError = useApiError()
  const { data, isLoading, isError, error, refetch } = useQuery(attributionQuery(days, projectId))

  if (isLoading) return <Skeleton className="h-64" />
  if (isError || !data) {
    return <ErrorState message={`${t(`icmd.cat.${categoryOfRequest(error)}`)} — ${translateError(error)}`} onRetry={() => void refetch()} />
  }

  const { total } = data
  if (total.eligible === 0) return <EmptyState title={t('icmd.attr.empty')} />

  const n = (v: number) => formatNumber(v, i18n.language)
  const channelNames = (key: string) => t(`platforms.${key}`, { defaultValue: t(`health.name.${key}`, { defaultValue: key }) })
  const withCampaign = data.campaigns.reduce((sum, c) => sum + c.leads, 0)

  return (
    <div className="space-y-3" data-testid="attribution-board">
      <div className="flex flex-wrap items-center gap-1.5" data-testid="attribution-pills">
        <MetricPill tone="good" icon={CheckCircle2} label={t('icmd.attr.verified')} value={n(total.verified)} testId="attr-verified" />
        <MetricPill tone="brand" icon={Sparkles} label={t('icmd.attr.inferred')} value={n(total.inferred)} testId="attr-inferred" />
        <MetricPill tone="warn" icon={CircleHelp} label={t('icmd.attr.unknown')} value={n(total.unattributed)} testId="attr-unknown" />
        <MetricPill tone="neutral" icon={Copy} label={t('icmd.attr.duplicates')} value={duplicates === null ? null : n(duplicates)} testId="attr-duplicates" />
        {total.unattributed > 0 && can.has(user, 'leads.export') && (
          <Link to="/data-quality" data-testid="attr-fix"><Button size="sm" variant="outline" icon={<Wrench className="size-3.5" />}>{t('icmd.attr.fix')}</Button></Link>
        )}
      </div>

      <div className="grid min-w-0 gap-3 xl:grid-cols-2">
        <FunnelBoard testId="attribution-funnel"
          stages={[
            { key: 'accepted', label: t('icmd.attr.stage.accepted'), count: total.eligible },
            { key: 'attributed', label: t('icmd.attr.stage.attributed'), count: total.evidenced },
            { key: 'campaign', label: t('icmd.attr.stage.campaign'), count: Math.min(withCampaign, total.evidenced) },
            { key: 'verified', label: t('icmd.attr.stage.verified'), count: total.verified },
          ]}
          sources={data.channels.filter((c) => c.channel !== 'unknown').map((c) => ({ key: c.channel, label: channelNames(c.channel), color: platformColor(c.channel), count: c.eligible }))} />
        <RankedRingBoard testId="attribution-ranked"
          rows={data.channels.map((c) => ({ key: c.channel, label: c.channel === 'unknown' ? t('icmd.attr.unknown') : channelNames(c.channel), color: platformColor(c.channel), values: { eligible: c.eligible, verified: c.verified, inferred: c.inferred, unknown: c.unattributed, percent: c.percent } }))}
          metrics={[
            { key: 'eligible', label: t('icmd.attr.stage.accepted'), format: n },
            { key: 'verified', label: t('icmd.attr.verified'), format: n },
            { key: 'inferred', label: t('icmd.attr.inferred'), format: n },
            { key: 'unknown', label: t('icmd.attr.unknown'), format: n },
            { key: 'percent', label: t('icmd.attr.coverage'), format: (v) => `${Math.round(v)}%`, additive: false },
          ]} />
      </div>

      {data.stages && (
        <FunnelBoard testId="attribution-outcome"
          stages={[
            { key: 'accepted', label: t('icmd.attr.stage.accepted'), count: total.eligible },
            { key: 'opportunity', label: t('icmd.attr.stage.opportunity'), count: Math.min(data.stages.opportunity, total.eligible) },
            { key: 'won', label: t('icmd.attr.stage.won'), count: Math.min(data.stages.won, data.stages.opportunity) },
          ]}
          />
      )}

      {data.reasons.length > 0 && (
        <ul className="flex min-w-0 flex-wrap gap-1.5" data-testid="attribution-reasons">
          {data.reasons.map((r) => <li key={r.reason}><MetricPill tone="warn" label={t(`icmd.attr.reason.${r.reason}`, { defaultValue: r.reason || t('icmd.attr.unknown') })} value={n(r.leads)} /></li>)}
        </ul>
      )}

      {total.unattributed > 0 && <AttributionGapsBoard />}
    </div>
  )
}
