import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, ArrowLeft, CheckCircle2, CircleSlash, FileWarning, PlugZap, Radio, ShieldAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow, Skeleton } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { AreaTrend } from '@/components/visual'
import { OriginsPanel } from '@/components/tracking/OriginsPanel'
import { fetchTrackingHealth, type Channel, type HealthRecommendation, type HealthStatus, type PlatformHealth } from '@/features/tracking'
import { formatNumber, formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'

const STATUS: Record<HealthStatus, { tone: 'good' | 'warn' | 'bad' | 'neutral'; Icon: typeof CheckCircle2 }> = {
  healthy: { tone: 'good', Icon: CheckCircle2 },
  attention: { tone: 'warn', Icon: AlertTriangle },
  risk: { tone: 'bad', Icon: ShieldAlert },
  idle: { tone: 'neutral', Icon: CircleSlash },
}

const TONE_VAR = { good: 'var(--color-success)', warn: 'var(--color-warning)', bad: 'var(--color-danger)', neutral: 'var(--color-ink-subtle)' }

const DAYS = [7, 14, 30] as const

/**
 * Is tracking working? Each platform one compact row: a word, the share of what it
 * sends is accepted, when it last spoke, what it refused, and whether sales are getting back to it.
 * The sentences on top are what to do about it.
 */
export function HealthPanel({ onGo, canEdit = false, onCreateLink = () => {}, onReconnect = () => {} }: { onGo: (tab: 'links' | 'attribution') => void; canEdit?: boolean; onCreateLink?: (channel: Channel | null) => void; onReconnect?: () => void }) {
  const { t, i18n } = useTranslation()
  const [days, setDays] = useState<(typeof DAYS)[number]>(7)

  const { data, isLoading } = useQuery({ queryKey: ['tracking-health', days], queryFn: () => fetchTrackingHealth(days), placeholderData: (p) => p, refetchInterval: 120_000 })

  const name = (p: string) => t(`tracking.platforms.${p}`)
  const sentence = (r: HealthRecommendation) => t(`tracking.rec.${r.key}`, { ...r.params, platform: r.platform ? name(r.platform) : '' })
  const summary = data?.summary

  return (
    <div className="space-y-3" data-testid="health-panel">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-3" data-testid="health-summary">
          <Stat icon={PlugZap} testId="hs-connected" label={t('tracking.health.connected')} value={summary ? `${summary.connected}/${summary.platforms}` : '—'} />
          <Stat icon={Radio} testId="hs-receiving" label={t('tracking.health.receiving')} value={summary ? `${summary.receiving}/${summary.platforms}` : '—'} />
          <Stat icon={ShieldAlert} testId="hs-risk" label={t('tracking.health.atRisk')} value={summary ? String(summary.at_risk) : '—'} tone={summary && summary.at_risk > 0 ? 'bad' : 'good'} />
          <Stat icon={FileWarning} testId="hs-unattributed" label={t('tracking.origins.paidGap')} value={summary?.unattributed_percent == null ? '—' : `${summary.unattributed_percent}%`} tone={summary?.unattributed_percent != null && summary.unattributed_percent >= 10 ? 'warn' : 'good'} />
        </div>
        <div role="group" aria-label={t('tracking.health.window')} className="inline-flex gap-1 rounded-full bg-[var(--color-chrome-fill)] p-1">
          {DAYS.map((d) => (
            <button key={d} type="button" aria-pressed={days === d} data-testid={`health-days-${d}`} onClick={() => setDays(d)}
              className={cn('pressable rounded-full px-3 py-1 text-[0.9375rem] font-semibold', days === d ? 'bg-[var(--color-surface)] shadow-[var(--shadow-card)]' : 'text-[var(--color-ink-muted)]')}>
              {t('dashboard.lastDays', { count: d })}
            </button>
          ))}
        </div>
      </div>

      <OriginsPanel days={days} canEdit={canEdit} onCreateLink={onCreateLink} onReconnect={onReconnect} />

      {data && data.recommendations.length > 0 && (
        <ul className="grid gap-2 md:grid-cols-2" data-testid="health-recommendations">
          {data.recommendations.map((r, i) => (
            <li key={`${r.key}-${r.platform}-${i}`} data-severity={r.severity} data-key={r.key}
              className={cn('flex items-center gap-3 rounded-[var(--radius-card)] border-s-4 bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]', r.severity === 'critical' ? 'border-s-[var(--color-danger)]' : 'border-s-[var(--color-warning)]')}>
              {r.severity === 'critical' ? <ShieldAlert className="size-5 shrink-0 text-[var(--color-danger)]" aria-hidden /> : <AlertTriangle className="size-5 shrink-0 text-[var(--color-warning)]" aria-hidden />}
              <span className="min-w-0 flex-1 text-[1rem] font-semibold">{sentence(r)}</span>
              {r.to !== 'health' && (
                <button type="button" onClick={() => onGo(r.to as 'links' | 'attribution')} className="pressable grid size-8 place-items-center rounded-full bg-[var(--color-surface-muted)]" aria-label={t(`tracking.tabs.${r.to}`)}>
                  <ArrowLeft className="size-4" aria-hidden />
                </button>
              )}
            </li>
          ))}
        </ul>
      )}

      {isLoading && !data ? <Skeleton className="h-72" /> : (
        <CompactList testId="health-platforms">
          {data?.platforms.map((p) => <PlatformCard key={p.platform} p={p} name={name(p.platform)} lang={i18n.language} />)}
        </CompactList>
      )}
    </div>
  )
}

function Stat({ icon: Icon, label, value, testId, tone = 'neutral' }: { icon: typeof PlugZap; label: string; value: string; testId: string; tone?: 'good' | 'warn' | 'bad' | 'neutral' }) {
  return (
    <div className="flex items-center gap-2 rounded-full bg-[var(--color-surface)] py-1 ps-1 pe-3 shadow-[var(--shadow-card)]" data-testid={testId}>
      <span className="grid size-8 place-items-center rounded-full" style={{ background: `color-mix(in srgb, ${TONE_VAR[tone]} 14%, transparent)`, color: TONE_VAR[tone] }}><Icon className="size-4" aria-hidden /></span>
      <span className="text-[1.125rem] font-extrabold tabular-nums" data-testid={`${testId}-value`}>{value}</span>
      <span className="text-[0.875rem] text-[var(--color-ink-muted)]">{label}</span>
    </div>
  )
}

function PlatformCard({ p, name, lang }: { p: PlatformHealth; name: string; lang: string }) {
  const { t } = useTranslation()
  const { tone } = STATUS[p.status]
  const rate = p.success_rate
  const notes = [
    p.rejected > 0 ? t('tracking.health.rejected', { count: p.rejected }) : null,
    p.duplicates > 0 ? t('tracking.health.duplicates', { count: p.duplicates }) : null,
    (p.missing_utm_percent ?? 0) > 0 ? t('tracking.health.noUtm', { percent: p.missing_utm_percent }) : null,
    p.organic_unknown > 0 ? t('tracking.health.organicUnknown', { count: p.organic_unknown }) : null,
    p.sync_state === 'error' ? t('tracking.health.syncError') : null,
    (p.unattributed_percent ?? 0) > 0 ? t('tracking.health.unattributed', { percent: p.unattributed_percent }) : null,
    p.offline && p.offline.won_waiting > 0 ? t('tracking.health.wonWaiting', { count: p.offline.won_waiting }) : null,
  ].filter(Boolean).join(' · ')

  return (
    <CompactRow
      testId={`health-${p.platform}`}
      title={name}
      subtitle={notes || t(`tracking.health.status.${p.status}`)}
      tone={tone as Tone}
      mark={t(`tracking.health.status.${p.status}`)}
      figure={<span data-testid={`health-${p.platform}-rate`}>{rate === null ? '—' : `${Math.round(rate)}%`}</span>}
    >
      <span className="flex min-w-0 shrink items-center gap-2" data-status={p.status}>
        <span className="sr-only" data-testid={`health-${p.platform}-status`}>{t(`tracking.health.status.${p.status}`)}</span>
        <span className="min-w-0 text-[0.8125rem] leading-tight">
          <span className="block truncate font-semibold" data-testid={`health-${p.platform}-events`}>{formatNumber(p.events, lang)} {t('tracking.health.events')}</span>
          <span className="block truncate text-[var(--color-ink-subtle)]" data-testid={`health-${p.platform}-last`}>{p.last_event_at ? formatRelative(p.last_event_at, lang) : t('tracking.health.never')}</span>
        </span>
        <span className="w-14 shrink-0" data-testid={`health-${p.platform}-trend`}><AreaTrend height={28} points={p.trend.map((value, i) => ({ label: String(i + 1), value }))} /></span>
        {p.offline && <span className="sr-only" data-testid={`health-${p.platform}-offline`} data-state={p.offline.state}>{t(`integrationState.${p.offline.state}`, { defaultValue: p.offline.state })}</span>}
      </span>
    </CompactRow>
  )
}
