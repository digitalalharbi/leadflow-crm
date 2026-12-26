import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, HelpCircle, Hourglass } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { FunnelBoard } from '@/components/boards/FunnelBoard'
import { OptionChips } from '@/components/boards/FilterChips'
import { MetricPill, Skeleton } from '@/components/ui'
import { LoadFailedStrip } from '@/components/messaging/LoadFailedStrip'
import { fetchChannelFunnel } from '@/features/communications'
import { formatNumber } from '@/lib/format'

const DAYS = [7, 30, 90] as const

/**
 * What became of one channel's messages: accepted by the provider, delivered, read, answered. The same board for
 * WhatsApp and email. A stage the provider never reported shows a dash and ends the funnel there; messages whose outcome
 * is not known are counted apart, and a link click is not a message so it is not a stage.
 */
export function ChannelFunnelBoard({ channel, period }: { channel: 'whatsapp' | 'email'; /** A page that already has a period control passes it here and this board draws none of its own. */ period?: number }) {
  const { t, i18n } = useTranslation()
  const [own, setDays] = useState<7 | 30 | 90>(30)
  const days: 7 | 30 | 90 = period === undefined ? own : period >= 90 ? 90 : period >= 30 ? 30 : 7
  const q = useQuery({ queryKey: ['channel-funnel', channel, days], queryFn: () => fetchChannelFunnel(channel, days), staleTime: 30_000 })
  const n = (v: number) => formatNumber(v, i18n.language)

  if (q.isLoading) return <Skeleton className="h-40" />
  if (q.isError) return <LoadFailedStrip testId="funnel-failed" onRetry={() => void q.refetch()} />
  if (!q.data) return null
  const d = q.data

  return (
    <section className="min-w-0 space-y-3 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3" data-testid={`funnel-${channel}`}>
      <header className="flex min-w-0 flex-wrap items-center gap-2">
        <h3 className="min-w-0 flex-1 truncate text-[0.9375rem] font-medium" title={t(`channelFunnel.title.${channel}`)}>{t(`channelFunnel.title.${channel}`)}</h3>
        {period === undefined && <OptionChips
          label={t('channelFunnel.period')}
          testId={`funnel-days-${channel}`}
          value={String(days)}
          onChange={(k) => setDays(Number(k) as 7 | 30 | 90)}
          options={DAYS.map((x) => ({ key: String(x), label: t('channelFunnel.days', { n: x }) }))}
        />}
      </header>
      {d.total === 0 ? (
        <p className="text-sm text-[var(--color-ink-muted)]" data-testid={`funnel-empty-${channel}`}>{t('channelFunnel.empty')}</p>
      ) : (
        <>
          <FunnelBoard
            testId={`funnel-board-${channel}`}
            stages={[
              { key: 'accepted', label: t('channelFunnel.stage.accepted'), count: d.stages.accepted },
              { key: 'delivered', label: t('channelFunnel.stage.delivered'), count: d.stages.delivered },
              { key: 'read', label: t('channelFunnel.stage.read'), count: d.stages.read },
              { key: 'answered', label: t('channelFunnel.stage.answered'), count: d.stages.answered },
            ]}
          />
          <div className="flex min-w-0 flex-wrap gap-1.5" data-testid={`funnel-apart-${channel}`}>
            <MetricPill icon={AlertTriangle} label={t('channelFunnel.failed')} value={n(d.failed)} tone={d.failed > 0 ? 'bad' : 'neutral'} />
            <MetricPill icon={HelpCircle} label={t('channelFunnel.unknown')} value={n(d.unknown)} tone={d.unknown > 0 ? 'warn' : 'neutral'} />
            <MetricPill icon={Hourglass} label={t('channelFunnel.pending')} value={n(d.pending)} tone="neutral" />
          </div>
        </>
      )}
    </section>
  )
}
