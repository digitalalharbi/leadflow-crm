import { useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { cn } from '@/lib/cn'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Download, GitCompareArrows, KeyRound, LockKeyhole, Printer, RefreshCw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, Input, Skeleton } from '@/components/ui'
import { ExecPageSection } from '@/components/reports/ExecPages'
import {
  AttributionSection, AutomationSection, CampaignsSection, ComparisonSection, FunnelSection, InsightsSection, InterestedSection, KpiCards, PlatformsSection,
  QualificationSection, RecommendationsSection, ReservationsSection, StatementSection, SourcesSection, TeamSection, TrackingHealthSection, TrendSection, useReportCtx, VisitsSection,
} from '@/components/reports/ReportSections'
import { AutomationShareSection, LossReasonsSection, SalesBreakdownSection, SalesIntelSection } from '@/components/reports/SalesIntelSections'
import { DecisionMetricsSection } from '@/components/reports/DecisionBoards'
import { MarketingSalesSection, QualitySection } from '@/components/reports/ChainSections'
import { BreakdownSection } from '@/components/reports/BreakdownTab'
import { AdComparisonSection, AdsSection, ContentSection, FormsSection, SiteSection } from '@/components/reports/ContentSiteBoards'
import { SalesFunnelSection } from '@/components/reports/SalesFunnelBoard'
import { RealEstateSection } from '@/components/reports/RealEstateSection'
import { useBrandingTheme, usesOwnColours } from '@/hooks/useBrandingTheme'
import { useDocumentTitle } from '@/lib/brand'
import { Logo } from '@/components/brand'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { platformColor } from '@/components/charts'
import { downloadSharedReport, fetchSharedReport, type SharedReportData } from '@/features/reportShares'
import type { Branding } from '@/types/api'

/** Only the colour matters to the theme; the rest of a Branding is the signed-in app's. */
function themeFor(color: string | null | undefined, name: string | null | undefined): Branding {
  // No colour of its own: the platform's emerald and pine, from the brand kit — useBrandingTheme treats them as "no choice".
  return { primary_color: color ?? '#1D5E52', secondary_color: '#0C2A25', system_name: name ?? null } as Branding
}

/**
 * `/reports/share/:token` — a live report somebody outside the workspace opens with a link.
 *
 * No sign-in and no app chrome: the workspace's name and colour, the sections the owner switched
 * on, and a quiet line saying when the numbers were taken. It refreshes itself, because the point
 * of a link over a PDF is that it is never out of date.
 */
export function SharedReportPage() {
  const { token = '' } = useParams()
  const { t } = useTranslation()
  const [password, setPassword] = useState<string | undefined>(() => {
    try { return sessionStorage.getItem(`share:${token}`) ?? undefined } catch { return undefined }
  })
  const [draft, setDraft] = useState('')
  // The platform a reader narrowed to; the server answers with that report, the link itself never changes.
  const [platform, setPlatform] = useState('')
  // A shorter period a reader chose (0 = the link's own); live links only, and never wider than the owner's.
  const [days, setDays] = useState(0)

  // The first answer is a view; the page asking again on its own is not another one.
  const loaded = useRef(false)

  const query = useQuery({
    queryKey: ['shared-report', token, password, platform, days],
    queryFn: () => fetchSharedReport(token, password, loaded.current, platform, days),
    // Choosing a platform keeps the page on screen while the narrowed report loads.
    placeholderData: keepPreviousData,
    // A link is never out of date: it asks again as often as the owner chose (a minute unless said otherwise).
    refetchInterval: (q) => (q.state.data?.kind === 'ok' ? Math.max(15, q.state.data.data.report.refresh_seconds ?? 60) * 1000 : false),
    retry: false,
  })

  const result = query.data
  useEffect(() => { if (result?.kind === 'ok') loaded.current = true }, [result])
  const brand = result?.kind === 'ok' ? result.data.workspace : result?.kind === 'password' ? result.workspace : null
  useBrandingTheme(brand ? themeFor(brand.color, null) : null)

  // `<report name> — مهتم`; a white-labelled workspace's name takes مهتم's place after the dash.
  useDocumentTitle(result?.kind === 'ok' ? result.data.report.name : null)

  if (query.isLoading || !result) {
    return <Shell><Skeleton className="h-64" /></Shell>
  }

  if (result.kind === 'gone' || result.kind === 'expired') {
    return (
      <Shell>
        <Card><CardBody className="py-12 text-center" data-testid={`shared-${result.kind}`}>
          <LockKeyhole className="mx-auto mb-3 size-8 text-[var(--color-ink-subtle)]" aria-hidden />
          <h1 className="t-section-title">{t(`share.public.${result.kind}`)}</h1>
          <p className="t-caption mt-1">{t(`share.public.${result.kind}Hint`)}</p>
        </CardBody></Card>
      </Shell>
    )
  }

  if (result.kind === 'password') {
    return (
      <Shell workspace={result.workspace.name}>
        <Card><CardBody className="mx-auto max-w-sm space-y-3 py-8" data-testid="shared-password">
          <KeyRound className="mx-auto size-7 text-[var(--brand)]" aria-hidden />
          <h1 className="t-section-title text-center">{result.name ?? t('share.public.title')}</h1>
          <form
            className="space-y-3"
            onSubmit={(e) => {
              e.preventDefault()
              try { sessionStorage.setItem(`share:${token}`, draft) } catch { /* private window: the password is simply asked again */ }
              setPassword(draft)
            }}
          >
            <Input type="password" label={t('share.password')} value={draft} autoFocus data-testid="shared-password-input" onChange={(e) => setDraft(e.target.value)} />
            {password !== undefined && <p className="t-caption text-[var(--color-danger)]" data-testid="shared-password-wrong">{t('share.public.wrongPassword')}</p>}
            <Button type="submit" className="w-full" data-testid="shared-password-submit">{t('share.public.open')}</Button>
          </form>
        </CardBody></Card>
      </Shell>
    )
  }

  return <ReportView data={result.data} refreshing={query.isFetching} platform={platform} onPlatform={setPlatform} days={days} onDays={setDays} onRefresh={() => void query.refetch()} download={{ token, password }} />
}

function Shell({ children, workspace }: { children: React.ReactNode; workspace?: string | null }) {
  return (
    <main className="mx-auto min-h-dvh max-w-6xl space-y-3 px-4 py-6" data-testid="shared-report">
      {/* A page with no workspace to show (gone, expired, locked) is the platform's own. */}
      <div className="flex justify-center"><Logo variant="auto" layout="horizontal" height={48} /></div>
      {workspace && <p className="t-caption text-center">{workspace}</p>}
      {children}
    </main>
  )
}

/** The sections that read best side by side take half a row; everything else a whole one. */
const HALF = new Set(['statement', 'interested', 'qualification', 'visits', 'reservations', 'automation', 'platforms', 'team', 'funnel', 'comparison', 'loss_reasons', 'automation_share'])

export function ReportView({ data, refreshing = false, platform = '', onPlatform, days = 0, onDays, onRefresh, download }: { data: SharedReportData; refreshing?: boolean; platform?: string; onPlatform?: (key: string) => void; days?: number; onDays?: (days: number) => void; onRefresh?: () => void; download?: { token: string; password?: string } }) {
  const { t, i18n } = useTranslation()
  const ctx = useReportCtx(data)
  // A report opens as a page; the same sections can be read one at a time as slides.
  const [mode, setMode] = useState<'page' | 'slides'>(data.report.default_view === 'slides' ? 'slides' : 'page')
  const [slide, setSlide] = useState(0)
  // A frozen report keeps its numbers, period and filters: no period, no refresh.
  const frozen = data.snapshot != null

  const render = (section: string) => {
    switch (section) {
      case 'kpi_volume':
      case 'kpi_cost':
      case 'kpi_revenue': return <KpiCards ctx={ctx} section={section} />
      case 'funnel': return <FunnelSection ctx={ctx} />
      case 'sales_funnel': return <SalesFunnelSection ctx={ctx} />
      case 'interested': return <InterestedSection ctx={ctx} />
      case 'qualification': return <QualificationSection ctx={ctx} />
      case 'visits': return <VisitsSection ctx={ctx} />
      case 'reservations': return <ReservationsSection ctx={ctx} />
      case 'trend': return <TrendSection ctx={ctx} />
      case 'comparison': return <ComparisonSection ctx={ctx} />
      case 'sales_intel': return <SalesIntelSection ctx={ctx} />
      case 'sales_breakdown': return <SalesBreakdownSection ctx={ctx} />
      case 'loss_reasons': return <LossReasonsSection ctx={ctx} />
      case 'decision_metrics': return <DecisionMetricsSection ctx={ctx} />
      case 'quality': return <QualitySection ctx={ctx} />
      case 'marketing_sales': return <MarketingSalesSection ctx={ctx} />
      case 'real_estate': return <RealEstateSection ctx={ctx} />
      case 'content': return <ContentSection ctx={ctx} />
      case 'site': return <SiteSection ctx={ctx} />
      case 'breakdown': return <BreakdownSection ctx={ctx} />
      case 'ads': return <AdsSection ctx={ctx} />
      case 'forms': return <FormsSection ctx={ctx} />
      case 'ad_comparison': return <AdComparisonSection ctx={ctx} />
      case 'automation_share': return <AutomationShareSection ctx={ctx} />
      case 'platforms': return <PlatformsSection ctx={ctx} />
      case 'campaigns': return <CampaignsSection ctx={ctx} />
      case 'attribution': return <AttributionSection ctx={ctx} />
      case 'team': return <TeamSection ctx={ctx} />
      case 'sources': return <SourcesSection ctx={ctx} />
      case 'automation': return <AutomationSection ctx={ctx} />
      case 'tracking_health': return <TrackingHealthSection ctx={ctx} />
      case 'insights': return <InsightsSection ctx={ctx} />
      case 'recommendations': return <RecommendationsSection ctx={ctx} />
      case 'statement': return <StatementSection ctx={ctx} />
      case 'exec_marketing':
      case 'exec_sales':
      case 'exec_automation':
      case 'exec_tracking': return <ExecPageSection page={section} data={data} />
      default: return null
    }
  }

  // Sections in order; the figures that sit next to each other become one block.
  const blocks = data.sections.reduce<({ kind: 'kpi'; sections: string[] } | { kind: 'section'; section: string })[]>((out, section) => {
    const last = out[out.length - 1]

    if (section.startsWith('kpi_')) {
      if (last?.kind === 'kpi') last.sections.push(section)
      else out.push({ kind: 'kpi', sections: [section] })
    } else if (render(section)) {
      out.push({ kind: 'section', section })
    }

    return out
  }, [])

  // A workspace that chose no colours of its own is shown as مهتم, logo and all; one that did keeps its own name alone.
  const platformLook = !usesOwnColours(data.workspace.color)

  const when = new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(data.report.generated_at))


  // Two half-width sections share a row; one left on its own takes the whole row instead of leaving a hole beside it.
  const spans = new Map<number, 'half' | 'full'>()
  let pending: number | null = null
  blocks.forEach((block, i) => {
    if (block.kind === 'section' && HALF.has(block.section)) {
      if (pending === null) pending = i
      else { spans.set(pending, 'half'); spans.set(i, 'half'); pending = null }
    } else if (pending !== null) {
      spans.set(pending, 'full')
      pending = null
    }
  })
  if (pending !== null) spans.set(pending, 'full')

  return (
    <main className="mx-auto min-h-dvh max-w-6xl space-y-3 px-4 py-6" data-testid="shared-report">
      {platformLook && <Logo variant="auto" layout="horizontal" height={44} />}

      <header className="flex flex-wrap items-end justify-between gap-2">
        <div>
          <div className="flex items-center gap-2">
            {data.workspace.logo_url && !platformLook && <img src={data.workspace.logo_url} alt={data.workspace.name ?? ''} className="size-8 rounded-md object-contain" data-testid="shared-logo" />}
            <p className="t-caption">{data.workspace.name}</p>
          </div>
          <h1 className="text-[1.5rem] font-extrabold" data-testid="shared-title">{data.report.name}</h1>
        </div>
        <div className="text-end">
          {/* The browser's own print dialog saves a PDF; the page prints cleanly (see the print rules in index.css). */}
          <button type="button" onClick={() => window.print()} className="pressable mb-1 inline-flex min-h-9 items-center gap-1.5 rounded-full px-3 text-[0.8125rem] font-semibold ring-1 ring-inset ring-[var(--color-border-strong)] hover:bg-[var(--color-chrome-fill)] print:hidden" data-testid="shared-save-pdf">
            <Printer className="size-3.5" aria-hidden />
            {t('share.public.savePdf')}
          </button>
          {!frozen && onRefresh && (
            <button type="button" onClick={onRefresh} title={t('share.public.refresh')} aria-label={t('share.public.refresh')} className="pressable mb-1 ms-1 inline-flex min-h-9 items-center gap-1.5 rounded-full px-3 text-[0.8125rem] font-semibold ring-1 ring-inset ring-[var(--color-border-strong)] hover:bg-[var(--color-chrome-fill)] print:hidden" data-testid="shared-refresh">
              <RefreshCw className={cn('size-3.5', refreshing && 'animate-spin')} aria-hidden />
              {t('share.public.refresh')}
            </button>
          )}
          {download && data.report.allow_download && (
            <span className="mb-1 ms-1 inline-flex gap-1 print:hidden" data-testid="shared-download">
              {(['xlsx', 'csv'] as const).map((format) => (
                <button key={format} type="button" onClick={() => void downloadSharedReport(download.token, format, download.password, platform, days)} title={t('share.public.download', { format: format.toUpperCase() })} aria-label={t('share.public.download', { format: format.toUpperCase() })} className="pressable inline-flex min-h-9 items-center gap-1.5 rounded-full px-3 text-[0.8125rem] font-semibold ring-1 ring-inset ring-[var(--color-border-strong)] hover:bg-[var(--color-chrome-fill)]" data-testid={`shared-download-${format}`}>
                  <Download className="size-3.5" aria-hidden />
                  {format.toUpperCase()}
                </button>
              ))}
            </span>
          )}
          <p className="t-caption tabular-nums" data-testid="shared-period">{data.report.from} → {data.report.to} · {frozen ? t('share.public.frozen') : t('share.public.live')}</p>
          {data.report.previous && (
            <span className="mt-1 inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] tabular-nums text-[var(--color-ink-muted)]" dir="ltr" data-testid="shared-previous-period" title={t('reportView.comparedWith', { from: data.report.previous.from, to: data.report.previous.to })}>
              <GitCompareArrows className="size-3.5" aria-hidden />
              {data.report.previous.from} → {data.report.previous.to}
            </span>
          )}
        </div>
      </header>

      {onPlatform && (data.report.platform_options?.length ?? 0) > 1 && (
        <FilterChips
          label={t('share.public.platform')}
          allLabel={t('share.public.allPlatforms')}
          testId="shared-platform"
          value={platform}
          onChange={(key) => { onPlatform(key); setSlide(0) }}
          options={data.report.platform_options!.map((k) => ({ key: k, label: t(`platforms.${k}`, { defaultValue: k }), color: platformColor(k) }))}
          className="print:hidden"
        />
      )}

      {/* One bar: the period and the refresh belong to a live link only, and only within what the owner allows. */}
      {!frozen && onDays && (data.report.period_options?.length ?? 0) > 1 && (
        <div className="flex flex-wrap items-center gap-2 print:hidden" data-testid="shared-bar">
          <OptionChips
            label={t('share.public.period')}
            testId="shared-days"
            value={String(days || data.report.period_picked || data.report.days)}
            onChange={(key) => { onDays(Number(key) === data.report.days ? 0 : Number(key)); setSlide(0) }}
            options={data.report.period_options!.map((d) => ({ key: String(d), label: t('share.public.days', { count: d }) }))}
          />
        </div>
      )}

      {blocks.length > 1 && (
        <OptionChips
          label={t('share.public.view')}
          testId="shared-view"
          value={mode}
          onChange={(key) => { setMode(key as 'page' | 'slides'); setSlide(0) }}
          options={[{ key: 'page', label: t('share.public.page') }, { key: 'slides', label: t('share.public.slides') }]}
          className="print:hidden"
        />
      )}

      {/* Sections in the order the owner chose; the ones that read well together share a row. In slides one shows at a time, and print shows them all. */}
      <div
        className="grid items-start gap-3 lg:grid-cols-2"
        data-testid="shared-sections"
        tabIndex={mode === 'slides' ? 0 : undefined}
        onKeyDown={(e) => {
          if (mode !== 'slides') return
          const dir = document.dir === 'rtl' ? -1 : 1
          if (e.key === 'ArrowRight') setSlide((i) => Math.min(blocks.length - 1, Math.max(0, i + dir)))
          if (e.key === 'ArrowLeft') setSlide((i) => Math.min(blocks.length - 1, Math.max(0, i - dir)))
        }}
      >
        {blocks.map((block, index) => {
          const hidden = mode === 'slides' && index !== slide ? 'hidden print:block' : ''

          return block.kind === 'kpi' ? (
            // Consecutive figures flow as one grid, whatever mix of volume, cost and revenue they are.
            <div key={block.sections[0]} data-section={block.sections.join(' ')} data-testid="shared-kpis" className={cn('grid min-w-0 grid-cols-[repeat(auto-fit,minmax(9.5rem,1fr))] gap-3 lg:col-span-2', hidden)}>
              {block.sections.map((section) => <KpiCards key={section} ctx={ctx} section={section as 'kpi_volume'} />)}
            </div>
          ) : (
            <div key={block.section} data-section={block.section} className={cn('min-w-0', (mode === 'slides' || spans.get(index) !== 'half') && 'lg:col-span-2', hidden)}>{render(block.section)}</div>
          )
        })}
      </div>

      {mode === 'slides' && blocks.length > 1 && (
        <nav className="flex items-center justify-center gap-3 print:hidden" aria-label={t('share.public.slides')} data-testid="shared-slides-nav">
          <button type="button" className="pressable inline-flex size-9 items-center justify-center rounded-full ring-1 ring-inset ring-[var(--color-border-strong)] disabled:opacity-40" aria-label={t('share.public.prev')} disabled={slide === 0} data-testid="shared-slide-prev" onClick={() => setSlide((i) => Math.max(0, i - 1))}>
            <ChevronRight className="size-4 rtl:rotate-0 ltr:rotate-180" aria-hidden />
          </button>
          <span className="flex items-center gap-1" aria-hidden>
            {blocks.map((block, i) => (
              <button key={block.kind === 'kpi' ? block.sections[0] : block.section} type="button" tabIndex={-1} onClick={() => setSlide(i)} data-testid={`shared-slide-dot-${i}`} className={cn('h-1.5 rounded-full transition-all', i === slide ? 'w-5 bg-[var(--brand)]' : 'w-1.5 bg-[var(--color-border-strong)]')} />
            ))}
          </span>
          <span className="t-caption tabular-nums" data-testid="shared-slide-count">{slide + 1} / {blocks.length}</span>
          <button type="button" className="pressable inline-flex size-9 items-center justify-center rounded-full ring-1 ring-inset ring-[var(--color-border-strong)] disabled:opacity-40" aria-label={t('share.public.next')} disabled={slide === blocks.length - 1} data-testid="shared-slide-next" onClick={() => setSlide((i) => Math.min(blocks.length - 1, i + 1))}>
            <ChevronLeft className="size-4 rtl:rotate-0 ltr:rotate-180" aria-hidden />
          </button>
        </nav>
      )}

      {data.sections.length === 0 && (
        <Card><CardBody className="py-10 text-center t-caption">{t('share.public.empty')}</CardBody></Card>
      )}

      <p className="t-caption flex items-center justify-center gap-1.5 text-center" data-testid="shared-generated">
        <RefreshCw className={cn('size-3.5', refreshing && 'animate-spin')} aria-hidden />
        <span title={t('share.public.generated', { when })} aria-label={t('share.public.generated', { when })} className="tabular-nums">{when}</span>
        {platformLook && <Logo variant="auto" layout="mark" height={20} className="ms-1 opacity-80" />}
      </p>
    </main>
  )
}
