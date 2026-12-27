import { useQuery } from '@tanstack/react-query'
import { Ban, CircleAlert, Clock, KeyRound, ShieldCheck, Copy, Download, Hourglass, ListChecks, ShieldX, Skull, TriangleAlert, type LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { LifecycleChips, useSourceLifecycle } from '@/components/integrations/command/LifecycleChips'
import { SilenceChips } from '@/components/integrations/command/SilenceChips'
import { InboundBlock } from '@/components/integrations/command/InboundBlock'
import { CapabilityChips } from '@/components/integrations/CapabilityChips'
import { useCapabilities, useCapabilitySummary } from '@/features/integrationCapabilities'
import type { HubChannel } from '@/features/integrationHub'
import { apiGet } from '@/lib/api'
import { cn } from '@/lib/cn'
import { formatRelative } from '@/lib/format'

export interface Coverage {
  channel: string
  period_days: number
  received: number
  duplicates: number
  rejected: number
  failed: number
  dead: number
  last_event_at: string | null
  quiet_minutes: number | null
  platform_count: number | null
  platform_count_reason?: string
}

export interface SourceQuestion { form: string | null; field: string; answered: number; distinct: number; values: { value: string; count: number }[] }

/** How long ago, in the smallest unit that reads plainly. Null stays a dash: never "0". */
/** The list behind a number: the same leads the server counted, by the same channel, kind and period. */
export const listOf = (channel: string, kind: 'received' | 'duplicates', days: number) => `/leads?source_channel=${encodeURIComponent(channel)}&source_kind=${kind}&source_days=${days}`

export function lagLabel(minutes: number | null, t: (k: string, o?: Record<string, unknown>) => string): string {
  if (minutes === null) return '—'
  if (minutes < 60) return t('ifacts.minutes', { n: minutes })
  if (minutes < 60 * 24) return t('ifacts.hours', { n: Math.floor(minutes / 60) })

  return t('ifacts.days', { n: Math.floor(minutes / 1440) })
}

function Pill({ icon: Icon, label, value, tone, testId, to }: { icon: LucideIcon; label: string; value: string; tone?: 'warn' | 'bad'; testId: string; to?: string }) {
  const className = cn('inline-flex min-w-0 items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-1 text-[0.8125rem] tabular-nums', to && 'pressable',
    tone === 'warn' && 'text-[var(--color-warning)]', tone === 'bad' && 'text-[var(--color-danger)]')
  const inner = (
    <>
      <Icon className="size-3.5 shrink-0" aria-hidden />
      <span className="truncate">{value}</span>
    </>
  )

  // A number with a list behind it opens that list; one without is plain.
  return to
    ? <Link to={to} title={label} aria-label={`${label}: ${value}`} data-testid={testId} className={className}>{inner}</Link>
    : <span title={label} aria-label={`${label}: ${value}`} data-testid={testId} className={className}>{inner}</span>
}

/**
 * What a connector can do, what it has delivered and what it holds, in one strip: capability icons, counted arrivals,
 * refusals, failures, the last success and the form fields it carries. Everything is read from the server for this
 * workspace; a platform's own count stays a dash until the platform's keys exist. No sentence, the names are tooltips.
 */
export function ChannelFacts({ channel }: { channel: HubChannel }) {
  const { t, i18n } = useTranslation()
  const caps = useCapabilities()
  const summary = useCapabilitySummary().data?.[channel.key]
  const lifecycle = useSourceLifecycle(channel.key).data
  const word = summary?.status ?? lifecycle?.status
  const coverage = useQuery({
    queryKey: ['integration-hub', 'coverage', channel.key],
    queryFn: () => apiGet<{ coverage: Coverage[] }>(`/integrations/hub/coverage?channel=${encodeURIComponent(channel.key)}`).then((r) => r.coverage.find((c) => c.channel === channel.key) ?? null),
    enabled: Boolean(channel.integration_id),
  })
  const questions = useQuery({
    queryKey: ['integration-hub', 'questions', channel.key],
    queryFn: () => apiGet<{ questions: SourceQuestion[] }>(`/integrations/hub/questions?channel=${encodeURIComponent(channel.key)}`).then((r) => r.questions),
    enabled: Boolean(channel.integration_id),
  })

  const c = coverage.data
  const fields = [...new Map((questions.data ?? []).map((q) => [q.field, q])).values()].slice(0, 8)
  const row = caps.data?.[channel.key]
  const lastOk = channel.sync?.last_success_at ?? channel.last_sync_at

  return (
    <div className="space-y-2 rounded-xl border border-[var(--color-line)] p-3" data-testid="channel-facts">
      <div className="flex flex-wrap items-center gap-2">
        {word && <Pill icon={ShieldCheck} label={t(`capabilities.status.${word}`)} value={t(`capabilities.status.${word}`)} tone={word === 'AWAITING_CREDENTIALS' ? 'warn' : undefined} testId="facts-status" />}
        {row && <CapabilityChips row={row} />}
        {!row && lifecycle && <LifecycleChips source={lifecycle} />}
      </div>
      <div className="flex flex-wrap gap-1.5">
        <Pill icon={Download} label={`${t('ifacts.received')} — ${t('ifacts.coverageOf', { n: c?.period_days ?? 30 })}`} value={c ? String(c.received) : '—'} testId="facts-received" to={c && c.received > 0 ? listOf(channel.key, 'received', c.period_days) : undefined} />
        <Pill icon={Copy} label={t('ifacts.duplicates')} value={c ? String(c.duplicates) : '—'} testId="facts-duplicates" to={c && c.duplicates > 0 ? listOf(channel.key, 'duplicates', c.period_days) : undefined} />
        <Pill icon={ShieldX} label={t('ifacts.rejected')} value={c ? String(c.rejected) : '—'} tone={c && c.rejected > 0 ? 'warn' : undefined} testId="facts-rejected" />
        <Pill icon={TriangleAlert} label={t('ifacts.failed')} value={c ? String(c.failed) : '—'} tone={c && c.failed > 0 ? 'warn' : undefined} testId="facts-failed" />
        <Pill icon={Skull} label={t('ifacts.dead')} value={c ? String(c.dead) : '—'} tone={c && c.dead > 0 ? 'bad' : undefined} testId="facts-dead" />
        <Pill icon={Clock} label={t('ifacts.lag')} value={lagLabel(c?.quiet_minutes ?? null, t)} testId="facts-lag" />
        <Pill icon={ListChecks} label={t('ifacts.lastOk')} value={lastOk ? formatRelative(lastOk, i18n.language) : t('ifacts.never')} testId="facts-last-ok" />
        {c && c.platform_count === null && <Pill icon={Ban} label={`${t('ifacts.platformCount')}: ${t('ifacts.awaiting')}`} value="—" testId="facts-platform-count" />}
        {channel.backing_off_until && <Pill icon={Hourglass} label={t('ifacts.backoff')} value={formatRelative(channel.backing_off_until, i18n.language)} tone="warn" testId="facts-backoff" />}
      </div>
      <InboundBlock integrationId={channel.integration_id} />
      <SilenceChips integrationId={channel.integration_id} />
      {(channel.error || (summary?.owner_needs ?? []).length > 0) && (
        <div className="flex flex-wrap gap-1.5" data-testid="facts-trouble">
          {channel.error && <Pill icon={CircleAlert} label={t('ifacts.lastError')} value={channel.error} tone="bad" testId="facts-error" />}
          {(summary?.owner_needs ?? []).map((name) => <Pill key={name} icon={KeyRound} label={`${t('ifacts.ownerNeeds')}: ${name}`} value={name} tone="warn" testId={`facts-need-${name}`} />)}
        </div>
      )}
      {fields.length > 0 && (
        <div className="flex flex-wrap gap-1" data-testid="facts-fields">
          {fields.map((q) => (
            <span key={q.field} title={`${q.form ?? ''} ${q.field}: ${q.answered}`} className="max-w-[10rem] truncate rounded-full bg-[var(--brand-soft)] px-2 py-0.5 text-[0.75rem] text-[var(--brand)]">{q.field}</span>
          ))}
        </div>
      )}
    </div>
  )
}
