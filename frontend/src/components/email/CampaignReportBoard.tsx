import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { RotateCw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Skeleton } from '@/components/ui'
import { FunnelBoard } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { FailureReason } from '@/components/messaging/FailureReason'
import { fetchCampaignReport } from '@/features/messageCampaigns'
import { formatNumber } from '@/lib/format'

// Mail gives no delivery receipt, so a zero means nothing reported, not that nothing arrived.
const known = (n: number) => (n > 0 ? n : null)

/**
 * One campaign's delivery board: the steps from queued to opened, the people it could not reach grouped by reason with
 * whose move it is, and where each group came from. "Resend" only writes a draft: the person approves its count
 * from the campaign list like any other.
 */
export function CampaignReportBoard({ uuid, onResend, resending }: { uuid: string; onResend: () => void; resending: boolean }) {
  const { t, i18n } = useTranslation()
  const [source, setSource] = useState('')
  const q = useQuery({ queryKey: ['message-campaigns', 'report', uuid], queryFn: () => fetchCampaignReport(uuid) })

  if (q.isLoading) return <Skeleton className="h-40 w-full" />
  if (q.isError || !q.data) return <p className="py-3 text-center text-[var(--color-ink-muted)]" data-testid="campaign-report-error">—</p>

  const r = q.data
  const num = (n: number) => formatNumber(n, i18n.language)
  const picked = r.sources.find((s) => s.platform === source)

  return (
    <div className="w-full min-w-0 space-y-3 rounded-xl bg-[var(--color-surface-muted)] p-3" data-testid={`campaign-report-${uuid}`}>
      <FunnelBoard
        testId={`campaign-funnel-${uuid}`}
        stages={[
          { key: 'queued', label: t('emailCampaigns.report.queued'), count: r.total },
          { key: 'sent', label: t('emailCampaigns.report.sent'), count: r.sent },
          { key: 'delivered', label: t('emailCampaigns.report.delivered'), count: known(r.delivered) },
          { key: 'read', label: t('emailCampaigns.report.read'), count: known(r.read) },
        ]}
        sources={r.sources.map((s) => ({ key: s.platform, label: t(`platforms.${s.platform}`, { defaultValue: s.platform }), color: platformColor(s.platform), count: s.count }))}
        activeSource={source}
        onSourceChange={setSource}
      />

      {picked && (
        <p className="flex items-center gap-2 text-[0.875rem]" data-testid="campaign-source-detail">
          <span aria-hidden className="size-2.5 rounded-full" style={{ background: platformColor(picked.platform) }} />
          <span className="font-semibold">{t(`platforms.${picked.platform}`, { defaultValue: picked.platform })}</span>
          <span className="tabular-nums text-[var(--color-danger)]" dir="ltr">{num(picked.failed)} / {num(picked.count)}</span>
          <span className="text-[var(--color-ink-muted)]">{t('emailCampaigns.report.failed')}</span>
        </p>
      )}

      {r.failed > 0 && (
        <div className="flex min-w-0 flex-wrap items-center gap-1.5" data-testid="campaign-failures">
          {r.failures.map((f) => <FailureReason key={f.group} group={f.group} kind={f.kind} actor={f.actor} count={f.count} />)}
          {r.bounced > 0 && <span className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem] font-semibold" data-testid="campaign-bounced">{t('emailCampaigns.report.bounced')} <span className="tabular-nums">{num(r.bounced)}</span></span>}
          {r.resendable !== null && (
            <Button size="sm" className="ms-auto" icon={<RotateCw className="size-4" />} disabled={r.resendable === 0} loading={resending} onClick={onResend} data-testid={`campaign-resend-${uuid}`}>
              {t('emailCampaigns.report.resend', { n: r.resendable })}
            </Button>
          )}
        </div>
      )}
    </div>
  )
}
