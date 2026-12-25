import { useMemo, useState } from 'react'
import { ArrowLeft, ArrowRight, Flag, PhoneCall, Trophy } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useSees } from '@/components/access/Gate'
import { CampaignMatrix, SERIES, TEMPERATURE_COLOR, humaniseHours, platformColor } from '@/components/charts'
import { FilterChips, Hint, OptionChips, RankedRingBoard, type RankedMetric, type RankedRow } from '@/components/boards'
import { Skeleton } from '@/components/ui'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import { can, useAuth } from '@/stores/auth'
import type { CampaignQualityRow, DashboardData } from '@/types/api'
import { analyticsRows, isNum, platformsOf, velocityScale } from './analyticsMath'
import { Panel } from './HomeBoard'

type View = 'speed' | 'campaigns' | 'map' | 'quality'

const STEP_ICON: Record<string, LucideIcon> = { to_contact: PhoneCall, to_qualify: Flag, to_win: Trophy }

/**
 * The second board: how fast, which campaigns, volume against quality, and how good the leads are,
 * as ONE component with chips choosing the view. It replaces four stacked cards that each had their
 * own shell. Everything reads the dashboard payload and the campaign-quality rows the page already
 * holds, so it follows the page's date, project and owner filters by construction; a figure nobody
 * has (no cost entered, a step nobody passed) shows a dash, never a zero.
 */
export function AnalyticsBoard({ data, campaigns, loading }: {
  data: DashboardData
  /** Null when this person cannot read reports. */
  campaigns: CampaignQualityRow[] | null
  loading: boolean
}) {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const canReports = can.viewReports(user) && campaigns !== null
  const seesVelocity = useSees('dashboard.chart.velocity')
  const seesCampaigns = useSees('dashboard.chart.campaign_quality')
  const seesQuality = useSees('dashboard.chart.lead_quality')

  const views = useMemo(() => {
    const list: { key: View; label: string }[] = []
    if (seesVelocity) list.push({ key: 'speed', label: t('analyticsBoard.speed') })
    if (canReports && seesCampaigns) list.push({ key: 'campaigns', label: t('analyticsBoard.campaigns') }, { key: 'map', label: t('analyticsBoard.map') })
    if (seesQuality) list.push({ key: 'quality', label: t('analyticsBoard.quality') })

    return list
  }, [seesVelocity, canReports, seesCampaigns, seesQuality, t])

  const [picked, setPicked] = useState<View | null>(null)
  const view = views.find((v) => v.key === picked)?.key ?? views[0]?.key

  if (!view) return null

  return (
    <Panel title={t('dashboard.analytics')} testId="analytics-board">
      <div className="space-y-3">
        <OptionChips label={t('dashboard.analytics')} testId="analytics-view" value={view} onChange={(k) => setPicked(k as View)} options={views} />
        {view === 'speed' && <Speed steps={data.velocity ?? []} />}
        {(view === 'campaigns' || view === 'map') && (loading ? <Skeleton className="h-48" /> : <Campaigns rows={campaigns ?? []} map={view === 'map'} />)}
        {view === 'quality' && <Quality quality={data.quality} />}
      </div>
    </Panel>
  )
}

/* ---------------------------------------------------------------- speed */

/** Three steps in a row with an arrow between: the median wait at each, the sample behind it as a tooltip. */
export function Speed({ steps }: { steps: DashboardData['velocity'] }) {
  const { t, i18n } = useTranslation()
  const Arrow = i18n.dir() === 'rtl' ? ArrowLeft : ArrowRight
  const scale = velocityScale(steps)

  if (scale === null) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="speed-empty">—</p>

  return (
    <ol className="flex flex-wrap items-stretch gap-2" data-testid="velocity-steps">
      {steps.map((step, index) => {
        const Icon = STEP_ICON[step.step] ?? Flag
        const measured = isNum(step.median_hours) && step.count > 0
        const label = t(`charts.velocity.${step.step}`)
        const sample = step.count === 0 ? t('charts.velocity.noneYet') : t('charts.velocity.basedOn', { count: step.count })

        return (
          <li key={step.step} className="flex min-w-0 flex-1 basis-full items-stretch gap-2 sm:basis-0" data-testid={`velocity-${step.step}`}>
            <div className="min-w-0 flex-1 rounded-xl border border-[var(--color-line)] p-3" title={`${label} · ${sample}`}>
              <div className="flex min-w-0 items-center gap-2">
                <span className="grid size-7 shrink-0 place-items-center rounded-full text-white" style={{ background: SERIES[index % SERIES.length] }} aria-hidden><Icon className="size-4" /></span>
                <span className="min-w-0 flex-1 truncate text-[0.875rem] text-[var(--color-ink-muted)]" title={label}>{label}</span>
                <Hint text={sample} />
              </div>
              <p className="mt-2 truncate text-[1.375rem] font-bold tabular-nums" dir="ltr" style={{ textAlign: 'start' }} data-testid={`velocity-${step.step}-value`}>
                {measured ? humaniseHours(step.median_hours as number, t) : '—'}
              </p>
              <span className="mt-1 block h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
                <span className="block h-full rounded-full" style={{ width: `${measured ? Math.max(3, ((step.median_hours as number) / scale) * 100) : 0}%`, background: SERIES[index % SERIES.length] }} />
              </span>
            </div>
            {index < steps.length - 1 && <Arrow className="hidden size-4 shrink-0 self-center text-[var(--color-ink-subtle)] sm:block" aria-hidden />}
          </li>
        )
      })}
    </ol>
  )
}

/* ------------------------------------------------------------ campaigns */

function Campaigns({ rows, map }: { rows: CampaignQualityRow[]; map: boolean }) {
  const { t, i18n } = useTranslation()
  const [platform, setPlatform] = useState('')
  const [by, setBy] = useState<'campaign' | 'platform'>('campaign')
  const num = (v: number) => formatNumber(v, i18n.language)
  const pct = (v: number) => `${formatNumber(Math.round(v * 10) / 10, i18n.language)}%`
  const money = (v: number) => formatMoneyCompact(v, 'SAR', i18n.language)
  const platforms = platformsOf(rows)
  const scoped = platform === '' ? rows : rows.filter((r) => r.platform === platform)

  const ranked = useMemo<RankedRow[]>(
    () => analyticsRows(rows, { platform, by }).map((r) => ({
      key: r.key,
      label: by === 'platform' ? t(`platforms.${r.platform}`, { defaultValue: r.platform }) : r.name,
      color: platformColor(r.platform),
      href: `/leads?platform[]=${encodeURIComponent(r.platform)}`,
      values: r.values,
    })),
    [rows, platform, by, t],
  )

  const metrics = useMemo<RankedMetric[]>(() => {
    const list: RankedMetric[] = ['leads', 'qualified', 'appointments', 'won'].map((key) => ({ key, label: t(`campaignQuality.${key}`), format: num }))
    list.push({ key: 'qualification_rate', label: t('campaignQuality.qualificationRate'), format: pct, additive: false })
    if (ranked.some((r) => isNum(r.values.spend))) list.push({ key: 'spend', label: t('campaigns.spend'), format: money }, { key: 'cpl', label: t('campaignQuality.costPerLead'), format: money, additive: false })

    return list
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ranked, i18n.language, t])

  if (rows.every((r) => r.leads === 0)) return <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="campaigns-empty">—</p>

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        {platforms.length > 1 && (
          <FilterChips testId="analytics-platform" label={t('boards.platforms')} allLabel={t('boards.filters.all')} value={platform} onChange={setPlatform}
            options={platforms.map((p) => ({ key: p, label: t(`platforms.${p}`, { defaultValue: p }), color: platformColor(p) }))} />
        )}
        {!map && (
          <OptionChips label={t('analyticsBoard.group')} testId="analytics-by" value={by} onChange={(k) => setBy(k as 'campaign' | 'platform')}
            options={[{ key: 'campaign', label: t('analyticsBoard.byCampaign') }, { key: 'platform', label: t('analyticsBoard.byPlatform') }]} />
        )}
        {map && <Hint text={t('campaignQuality.matrixHint')} />}
      </div>

      {map
        ? (scoped.filter((r) => r.leads > 0).length < 2
          ? <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="matrix-empty">—</p>
          : <CampaignMatrix rows={scoped} />)
        : <RankedRingBoard key={`${by}:${platform}`} rows={ranked} metrics={metrics} initialMetric="leads" limit={6} testId="analytics-campaigns" />}
    </div>
  )
}

/* -------------------------------------------------------------- quality */

/** Hot, warm and cold as the shared ring and ranked list; each row opens the leads it counts. */
export function Quality({ quality }: { quality: DashboardData['quality'] }) {
  const { t, i18n } = useTranslation()
  const rows: RankedRow[] = quality.filter((q) => q.count > 0).map((q) => ({
    key: q.key,
    label: t(`temperature.${q.key}`),
    color: TEMPERATURE_COLOR[q.key] ?? 'var(--brand)',
    href: q.key === 'hot' ? '/leads?view=hot' : `/leads?temperature[]=${q.key}&open=1`,
    values: { count: q.count },
  }))

  return (
    <RankedRingBoard rows={rows} metrics={[{ key: 'count', label: t('dashboard.qualityTitle'), format: (v) => formatNumber(v, i18n.language) }]} initialMetric="count" testId="analytics-quality" />
  )
}

