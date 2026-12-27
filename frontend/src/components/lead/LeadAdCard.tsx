import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Card, CardBody } from '@/components/ui'
import { CompactRow } from '@/components/ui/CompactRow'
import { apiGet } from '@/lib/api'
import { can, useAuth } from '@/stores/auth'

type Level = 'campaign' | 'ad_set' | 'ad'
const LEVELS: Level[] = ['campaign', 'ad_set', 'ad']

interface ChainStep { level: string; id: string | null; name: string | null }
interface Breakdown { lost_reasons: Array<{ key: string; label: string | null; count: number }>; last_outcomes: Array<{ outcome: string; count: number }> }
interface KpiRow { external_id: string | null; name: string | null; kpis: Record<string, { value: number | null }>; breakdown?: Breakdown }

const day = (d: Date) => d.toISOString().slice(0, 10)

/**
 * Where this lead came from, level by level (campaign, ad set, ad), and what became of everyone that ad brought:
 * why they were lost and how their last call ended. The numbers are the ad's own rows from /ad-kpis (a split of the
 * same leads the funnel counts), never a second figure; an absent step or a person without access reads "—".
 */
export function LeadAdCard({ leadId, createdAt }: { leadId: string; createdAt?: string | null }) {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const [level, setLevel] = useState<Level>('campaign')
  const allowed = can.has(user, 'campaigns.view')

  const chain = useQuery({ queryKey: ['lead-ad-chain', leadId], queryFn: () => apiGet<{ chain: ChainStep[] }>(`/leads/${leadId}/ad-chain`) })
  const step = chain.data?.chain.find((s) => s.level === level)
  const from = day(new Date(new Date(createdAt ?? Date.now()).getTime() - 400 * 86_400_000))
  const rows = useQuery({
    queryKey: ['lead-ad-kpis', leadId, level, step?.id],
    queryFn: () => apiGet<{ rows: KpiRow[] }>('/ad-kpis', { level, from, to: day(new Date(Date.now() + 86_400_000)), breakdown: 1 }),
    enabled: allowed && Boolean(step?.id),
    retry: false,
  })
  const row = rows.data?.rows.find((r) => r.external_id === step?.id)
  const none = <span className="t-caption">—</span>

  if (chain.isLoading || !chain.data) return null
  const present = LEVELS.filter((l) => chain.data.chain.find((s) => s.level === l)?.id)
  if (present.length === 0) return null

  return (
    <Card data-testid="lead-ad-card">
      <CardBody className="space-y-2 p-3">
        <OptionChips
          label={t('leadAds.title')}
          testId="lead-ad-levels"
          value={level}
          onChange={(k) => setLevel(k as Level)}
          options={LEVELS.map((l) => ({ key: l, label: t(`leadAds.level.${l}`) }))}
        />
        <p className="truncate text-[0.9375rem] font-semibold" title={step?.name ?? undefined} data-testid="lead-ad-name">{step?.name ?? step?.id ?? '—'}</p>
        {!step?.id ? none : !allowed ? none : rows.isLoading ? null : !row?.breakdown ? none : (
          <div className="space-y-1" data-testid="lead-ad-breakdown">
            <p className="t-caption">{t('leadAds.lost')} {row.kpis.lost?.value ?? '—'}</p>
            {row.breakdown.lost_reasons.length === 0 ? none : row.breakdown.lost_reasons.map((r) => (
              <CompactRow key={r.key} title={r.label ?? t(`leadAds.reason.${r.key}`, { defaultValue: r.key })} figure={<b className="tabular-nums">{r.count}</b>} testId={`lead-ad-lost-${r.key}`} />
            ))}
            <p className="t-caption">{t('leadAds.lastCall')}</p>
            {row.breakdown.last_outcomes.length === 0 ? none : row.breakdown.last_outcomes.map((o) => (
              <CompactRow key={o.outcome} title={t(`leadAds.outcome.${o.outcome}`, { defaultValue: o.outcome })} figure={<b className="tabular-nums">{o.count}</b>} testId={`lead-ad-outcome-${o.outcome}`} />
            ))}
          </div>
        )}
      </CardBody>
    </Card>
  )
}
