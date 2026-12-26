import { ApiError } from '@/lib/api'
import { useDocumentTitle } from '@/lib/brand'
import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ArrowLeft, ArrowRight, Film, Image as ImageIcon, LayoutGrid, RefreshCcw, Type, Users, Waves } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Button, Card, CardBody, ErrorState, MetricPill, PageHeader, Skeleton } from '@/components/ui'
import { TONE_TINT } from '@/components/visual/tones'
import { OptionChips } from '@/components/boards/FilterChips'
import { FunnelBoard } from '@/components/boards/FunnelBoard'
import { AreaTrend, Donut, RingProgress, StatusPill, healthTone, type DonutSegment, type StatusKey } from '@/components/visual'
import { CLASSIFICATION_COLOR, CLASSIFICATION_ORDER } from '@/components/visual/classification'
import { platformColor } from '@/components/charts'
import { useCampaign, type CampaignAd, type CampaignDetailData, type CampaignRow } from '@/features/campaigns'
import { CampaignActions } from '@/components/campaigns/CampaignActions'
import { ProposalInbox } from '@/components/campaigns/ProposalInbox'
import { useApiError } from '@/hooks/useApiError'
import { formatMoneyCompact, formatNumber } from '@/lib/format'

const STATUS: Record<CampaignRow['status'], StatusKey | null> = { active: 'active', paused: 'paused', ended: 'completed', unknown: null }

/**
 * One campaign: what it cost, what it brought, which ad is carrying it.
 *
 * Ten numbers on top because those are the ten a media buyer asks about, and
 * each is computed from both halves — platform spend over CRM outcomes. Then
 * the funnel, the quality of what arrived and the days, then the ads as
 * previews ranked by qualified leads.
 */
export function CampaignDetailPage() {
  const { id = '' } = useParams()
  const { t, i18n } = useTranslation()
  const translateError = useApiError()
  const [days, setDays] = useState(30)
  const { data, isLoading, isError, error, refetch } = useCampaign(id, days)
  // The tab reads `<campaign> — مهتم`.
  useDocumentTitle(data?.campaign?.name ?? null)
  const Back = i18n.dir() === 'rtl' ? ArrowRight : ArrowLeft

  if (isError) return <Card><ErrorState message={translateError(error)} onRetry={error instanceof ApiError && error.status === 404 ? undefined : () => void refetch()} back={{ to: '/campaigns', label: t('nav.campaigns') }} /></Card>
  if (isLoading || !data) {
    return (
      <div className="space-y-3" aria-busy="true">
        <Skeleton className="h-10 w-64" />
        <Skeleton className="h-40" />
        <Skeleton className="h-64" />
      </div>
    )
  }

  const c = data.campaign
  const money = (v: number | null) => formatMoneyCompact(v, c.currency ?? data.currency, i18n.language)
  const status = STATUS[c.status]
  const dateLabel = (iso: string) =>
    new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short' }).format(new Date(iso))

  const figures: [string, string][] = [
    ['spend', money(c.spend)],
    ['revenue', money(c.revenue || null)],
    ['roas', c.roas === null ? '—' : `${c.roas}x`],
    ['leads', formatNumber(c.leads, i18n.language)],
    ['qualified', formatNumber(c.qualified, i18n.language)],
    ['won', formatNumber(c.won, i18n.language)],
    ['cpl', money(c.cpl)],
    ['cpql', money(c.cpql)],
    ['cpo', money(c.cost_per_opportunity ?? null)],
    ['cpa', money(c.cpa)],
    ['revenuePerLead', money(c.revenue_per_lead)],
  ]

  const quality: DonutSegment[] = CLASSIFICATION_ORDER.map((key) => ({
    key,
    label: t(`classification.${key}`),
    value: data.classification.find((x) => x.key === key)?.count ?? 0,
    color: CLASSIFICATION_COLOR[key],
  }))

  // Every day of the window, so a quiet day is a low point and not a gap.
  const byDay = new Map(data.leads_daily.map((d) => [d.date, d.count]))
  const daily: { label: string; value: number }[] = []
  for (let d = new Date(`${data.from}T00:00:00Z`); d <= new Date(`${data.to}T00:00:00Z`); d.setUTCDate(d.getUTCDate() + 1)) {
    const key = d.toISOString().slice(0, 10)
    daily.push({ label: dateLabel(key), value: byDay.get(key) ?? 0 })
  }

  return (
    <div className="space-y-3" data-testid="campaign-detail">
      <Link to="/campaigns" className="inline-flex items-center gap-1.5 text-[0.9375rem] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
        <Back className="size-4" aria-hidden />
        {t('campaigns.title')}
      </Link>

      <PageHeader
        title={c.name}
        subtitle={[t(`platforms.${c.platform}`, { defaultValue: c.platform }), c.project?.name, c.account].filter(Boolean).join(' · ')}
        actions={
          <div className="flex min-w-0 max-w-full flex-wrap items-center gap-2">
            {status && <StatusPill status={status} />}
            <CampaignActions campaign={c} />
            <OptionChips label={t('common.date')} testId="campaign-days" value={String(days)} onChange={(key) => setDays(Number(key))} options={[7, 30, 90].map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))} />
            <Link to={`/leads?campaign_name=${encodeURIComponent(c.name)}`}>
              <Button variant="outline" icon={<Users className="size-4" />}>{t('campaigns.openLeads')}</Button>
            </Link>
          </div>
        }
      />

      {/* One board of figures: the three that decide (spend, revenue, return) as tiles, the counts and unit costs as pills. */}
      <Card data-testid="campaign-figures">
        <CardBody className="space-y-2.5">
          <div className="grid grid-cols-3 gap-2">
            {figures.slice(0, 3).map(([key, value], index) => (
              <div key={key} data-testid={`cf-${key}`} className="min-w-0 rounded-[var(--radius-control)] px-3 py-2" style={{ background: TONE_TINT[index === 2 ? 'good' : index === 1 ? 'brand' : 'neutral'] }}>
                <span className="block truncate text-[1.375rem] font-extrabold leading-tight tabular-nums" dir="ltr" title={value}>{value}</span>
                <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]">{t(`campaigns.figure.${key}`)}</span>
              </div>
            ))}
          </div>
          <div className="grid grid-cols-2 gap-1.5 sm:grid-cols-4 lg:grid-cols-7">
            {figures.slice(3).map(([key, value]) => (
              <MetricPill key={key} testId={`cf-${key}`} label={t(`campaigns.figure.${key}`)} value={value === '—' ? null : value} tone={['leads', 'qualified', 'won'].includes(key) ? 'brand' : 'neutral'} className="w-full justify-between px-3 py-1.5" />
            ))}
          </div>
        </CardBody>
      </Card>

      <div className="grid gap-3 lg:grid-cols-12">
        <Card className="lg:col-span-5">
          <CardBody>
            <div className="mb-3 flex items-center justify-between gap-2">
              <h2 className="t-card-title">{t('campaigns.quality')}</h2>
              {c.quality_score !== null && (
                <span className="flex items-center gap-2 text-[0.875rem] text-[var(--color-ink-muted)]" data-testid="detail-quality-score">
                  {t('campaigns.qualityScore')}
                  <RingProgress size={40} thickness={5} value={c.quality_score} tone={healthTone(c.quality_score)}>
                    <span className="text-[0.875rem] font-bold tabular-nums">{c.quality_score}</span>
                  </RingProgress>
                </span>
              )}
            </div>
            <FunnelBoard
              testId="campaign-detail-funnel"
              stages={(['leads', 'valid', 'engaged', 'qualified', 'appointments', 'won'] as const).map((key) => ({
                key,
                label: t(`campaigns.stage.${key}`),
                count: c[key],
                cost: c.spend !== null && c[key] > 0 ? money(Math.round(c.spend / c[key])) : null,
              }))}
            />
          </CardBody>
        </Card>
        <Card className="lg:col-span-3">
          <CardBody>
            <h2 className="t-card-title mb-3">{t('pipelineBoard.quality')}</h2>
            <Donut size={120} thickness={14} legend="below" centerValue={formatNumber(c.leads, i18n.language)} segments={quality} testId="campaign-quality-donut" />
          </CardBody>
        </Card>
        <Card className="lg:col-span-4">
          <CardBody>
            <h2 className="t-card-title mb-3">{t('campaigns.leadsPerDay')}</h2>
            <AreaTrend points={daily} height={300} axes valueLabel={t('campaigns.leadsPerDay')} testId="campaign-leads-trend" />
          </CardBody>
        </Card>
      </div>

      <FeedbackLoop feedback={data.feedback} />

      <ProposalInbox campaignId={c.id} currency={c.currency ?? data.currency} />

      <section>
        <h2 className="t-card-title mb-2 px-1">{t('campaigns.ads')}</h2>
        {data.ads.length === 0 ? (
          <Card><CardBody><p className="py-6 text-center text-[0.9375rem] text-[var(--color-ink-subtle)]">{t('campaigns.noAds')}</p></CardBody></Card>
        ) : (
          <div className="flex flex-wrap gap-3 [&>*]:min-w-0 [&>*]:grow [&>*]:basis-[19rem]" data-testid="ad-grid">
            {data.ads.map((ad) => <AdCard key={ad.id} ad={ad} money={money} platform={c.platform} />)}
          </div>
        )}
      </section>
    </div>
  )
}

/**
 * What this campaign's ad platform has been told about the people it brought:
 * qualified, booked, sold. It is the loop that lets the platform's algorithm
 * optimise for customers instead of for form submissions — and an outcome that
 * could not be matched to a person on the platform is shown as such, not hidden.
 */
export function FeedbackLoop({ feedback }: { feedback: CampaignDetailData['feedback'] }) {
  const { t } = useTranslation()
  const events = ['qualified', 'appointment', 'won'] as const
  const total = (e: (typeof events)[number]) => Object.values(feedback[e] ?? {}).reduce((a, b) => a + (b ?? 0), 0)

  if (events.every((e) => total(e) === 0)) return null

  // One card per outcome, in the automation board's logic: what reached the platform, then what to do about the rest.
  return (
    <section data-testid="feedback-loop">
      <h2 className="t-card-title mb-2 flex items-center gap-1.5 px-1"><RefreshCcw className="size-4 text-[var(--brand)]" aria-hidden />{t('campaigns.feedback.title')}</h2>
      <BoardGrid min="14rem">
        {events.map((e) => {
          const f = feedback[e] ?? {}
          const sent = f.sent ?? 0
          const waiting = (f.pending ?? 0) + (f.awaiting_credentials ?? 0)
          const lost = (f.unmatchable ?? 0) + (f.failed ?? 0)
          const all = sent + waiting + lost
          const tone = lost > 0 ? 'bad' : waiting > 0 ? 'warn' : 'good'

          return (
            <BoardCard
              key={e}
              testId={`feedback-${e}`}
              title={t(`campaigns.feedback.${e}`)}
              tone={tone}
              figure={<span dir="ltr">{sent}/{all}</span>}
              share={all > 0 ? (sent / all) * 100 : null}
              what={
                <div className="flex flex-wrap gap-1.5">
                  <MetricPill label={t('campaigns.feedback.sent')} tone="good" value={formatNumber(sent)} />
                  <MetricPill label={t('campaigns.feedback.waiting')} tone={waiting > 0 ? 'warn' : 'neutral'} value={formatNumber(waiting)} />
                  <MetricPill label={t('campaigns.feedback.lost')} tone={lost > 0 ? 'bad' : 'neutral'} value={formatNumber(lost)} />
                </div>
              }
              decision={lost > 0 ? t('campaigns.feedback.doLost') : waiting > 0 ? t('campaigns.feedback.doWaiting') : t('campaigns.feedback.allSent')}
            />
          )
        })}
      </BoardGrid>
    </section>
  )
}

const FORMAT_ICON = { video: Film, image: ImageIcon, carousel: LayoutGrid } as const

export function AdCard({ ad, money, platform }: { ad: CampaignAd; money: (v: number | null) => string; platform: string }) {
  const { t, i18n } = useTranslation()
  const FormatIcon = FORMAT_ICON[(ad.creative?.format ?? '') as keyof typeof FORMAT_ICON] ?? Type
  const status = STATUS[ad.status]
  const total = Math.max(1, ad.leads)

  return (
    <article className="overflow-hidden rounded-[var(--radius-card)] bg-[var(--color-surface)] shadow-[var(--shadow-card)]" data-testid="ad-card">
      {/* The creative itself where the platform gave a picture of it; its kind where it did not. */}
      <div className="relative grid h-32 place-items-center bg-[var(--color-chrome-fill)]">
        {ad.creative?.thumbnail_url ? (
          <img src={ad.creative.thumbnail_url} alt="" className="size-full object-cover" loading="lazy" referrerPolicy="no-referrer" />
        ) : (
          <FormatIcon className="size-8 text-[var(--color-ink-subtle)]" aria-hidden />
        )}
        <span className="absolute start-2 top-2 size-2.5 rounded-full ring-2 ring-[var(--color-surface)]" style={{ background: platformColor(platform) }} aria-hidden />
        {status && <span className="absolute end-2 top-2"><StatusPill status={status} iconOnly /></span>}
        {ad.fatigue !== null && ad.fatigue >= 30 && (
          <span
            className="absolute bottom-2 start-2 inline-flex items-center gap-1 rounded-full bg-[var(--color-surface)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-warning)] shadow-[var(--shadow-card)]"
            title={t('agentsPanel.finding.fatigue')}
            data-testid="ad-fatigue"
          >
            <Waves className="size-3" aria-hidden />
            <span dir="ltr">{ad.fatigue}%</span>
          </span>
        )}
      </div>
      <div className="space-y-2 p-3">
        <p className="truncate text-[0.9375rem] font-semibold" dir="auto" title={ad.name}>{ad.name}</p>
        {ad.creative?.headline && <p className="truncate text-[0.875rem] text-[var(--color-ink-muted)]" dir="auto" title={ad.creative.headline}>{ad.creative.headline}</p>}
        <div className="flex h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
          <span style={{ width: `${(ad.qualified / total) * 100}%`, background: 'var(--color-status-qualified)' }} />
          <span style={{ width: `${(ad.cold / total) * 100}%`, background: 'var(--color-status-invalid)', opacity: 0.45, marginInlineStart: 'auto' }} />
        </div>
        <dl className="grid grid-cols-4 gap-1 text-center">
          {[
            ['leads', formatNumber(ad.leads, i18n.language)],
            ['qualifiedShort', formatNumber(ad.qualified, i18n.language)],
            ['ctr', ad.ctr === null ? '—' : `${ad.ctr}%`],
            ['cpql', money(ad.cpql)],
          ].map(([key, value]) => (
            <div key={key} className="min-w-0">
              <dd className="truncate text-[0.9375rem] font-semibold tabular-nums" dir="ltr">{value}</dd>
              <dt className="truncate text-[0.8125rem] text-[var(--color-ink-subtle)]">{t(`campaigns.${key}`)}</dt>
            </div>
          ))}
        </dl>
        {/* What the numbers say, an arrow, what to do about it — the same verdict the creatives screen gives. */}
        <div className="grid grid-cols-[1fr_auto_1fr] items-stretch gap-1.5 text-[0.8125rem]" data-testid="ad-verdict" data-tone={ad.fatigue !== null && ad.fatigue >= 30 ? 'warn' : 'good'}>
          <span className="flex min-w-0 items-center gap-1 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-2 py-1.5 text-[var(--color-ink-muted)]">
            <Waves className="size-3.5 shrink-0" aria-hidden />
            <span className="truncate">{ad.fatigue === null ? t('creatives.verdict.noSignal') : t('creatives.verdict.fatigue', { value: ad.fatigue })}</span>
          </span>
          <ArrowRight className="size-4 self-center text-[var(--color-ink-subtle)] rtl:rotate-180" aria-hidden />
          <span className="flex min-w-0 items-center rounded-[var(--radius-control)] px-2 py-1.5 font-medium" style={{ background: ad.fatigue !== null && ad.fatigue >= 30 ? TONE_TINT.warn : TONE_TINT.good }}>
            <span className="truncate">{ad.fatigue === null ? '—' : ad.fatigue >= 30 ? t('creatives.verdict.replace') : t('creatives.verdict.keep')}</span>
          </span>
        </div>
      </div>
    </article>
  )
}
