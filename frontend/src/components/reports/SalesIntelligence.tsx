import { Clock, Info, PhoneCall, Trophy } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, Skeleton } from '@/components/ui'
import { RankedRingBoard } from '@/components/boards'
import { SERIES } from '@/components/charts/palette'
import { useSalesPerformance } from '@/features/salesPerformance'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

/**
 * Each rep, and how they are doing for the leads they were *given*, as ONE ring + ranked board: the team's own figures lead as
 * small marks, the chips switch what the ring and the list measure (volume and sales add up on the ring, every rate and the
 * sales-above-expected only rank). A rep on a handful of leads is marked as such; a rate nobody has is a dash, never zero.
 */
export function SalesIntelligence({ dateFrom, projectId }: { dateFrom?: string; projectId?: string }) {
  const { t, i18n } = useTranslation()
  const days = dateFrom ? Math.min(365, Math.max(1, Math.ceil((Date.now() - new Date(dateFrom).getTime()) / 86_400_000) + 1)) : 30
  const { data, isLoading } = useSalesPerformance(days, projectId ?? '')

  if (isLoading) return <Skeleton className="h-64" />
  if (!data || data.reps.length === 0) return null

  const num = (v: number) => formatNumber(v, i18n.language)
  const pct = (v: number | null) => (v === null ? '—' : `${v}%`)
  const rate = (v: number) => `${Math.round(v)}%`
  const marks = [
    { key: 'close', icon: Trophy, label: t('salesIntel.team.close'), value: pct(data.team.close_rate), tone: 'text-[var(--brand)]' },
    { key: 'contact', icon: PhoneCall, label: t('salesIntel.team.contact'), value: pct(data.team.contact_rate), tone: '' },
    { key: 'sla', icon: Clock, label: t('salesIntel.team.sla', { minutes: data.team.sla_target_minutes }), value: pct(data.team.sla_compliance), tone: (data.team.sla_compliance ?? 0) >= 80 ? 'text-[var(--brand)]' : 'text-[var(--color-warning,#b45309)]' },
    { key: 'leads', icon: Info, label: t('salesIntel.team.leads'), value: num(data.team.leads), tone: '' },
  ]

  return (
    <Card className="min-w-0 space-y-3 p-4" data-testid="sales-intelligence">
      <div className="grid grid-cols-2 gap-2 lg:grid-cols-4">
        {marks.map((m) => (
          <div key={m.key} data-testid={`si-${m.key}`} className="flex min-w-0 items-center gap-2 rounded-xl bg-[var(--color-chrome-fill)] px-3 py-2" title={m.label}>
            <m.icon className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
            <span className="min-w-0 flex-1 truncate text-[0.875rem] text-[var(--color-ink-muted)]">{m.label}</span>
            <span className={cn('text-[1.125rem] font-bold tabular-nums', m.tone)} dir="ltr" data-testid={`si-${m.key}-value`}>{m.value}</span>
          </div>
        ))}
      </div>
      <RankedRingBoard
        testId="si-ranking"
        initialMetric="won_vs_expected"
        rows={data.reps.map((rep, i) => ({
          key: rep.id ?? rep.name,
          label: rep.small_sample ? `${rep.name} · ${t('salesIntel.small')}` : rep.name,
          color: SERIES[i % SERIES.length],
          values: {
            leads: rep.leads, won: rep.won, won_vs_expected: rep.won_vs_expected,
            contact_rate: rep.contact_rate, interested_rate: rep.interested_rate, visit_rate: rep.visit_rate,
            close_rate: rep.close_rate, sla_compliance: rep.sla_compliance,
          },
        }))}
        metrics={[
          { key: 'won_vs_expected', label: t('salesIntel.rankTitle'), format: (v) => `${v > 0 ? '+' : ''}${v}`, additive: false },
          { key: 'leads', label: t('salesIntel.team.leads'), format: num },
          { key: 'won', label: t('salesIntel.won'), format: num },
          { key: 'contact_rate', label: t('salesIntel.rate.contact_rate'), format: rate, additive: false },
          { key: 'interested_rate', label: t('salesIntel.rate.interested_rate'), format: rate, additive: false },
          { key: 'visit_rate', label: t('salesIntel.rate.visit_rate'), format: rate, additive: false },
          { key: 'close_rate', label: t('salesIntel.rate.close_rate'), format: rate, additive: false },
          { key: 'sla_compliance', label: t('salesIntel.rate.sla_compliance'), format: rate, additive: false },
        ]}
      />
    </Card>
  )
}
