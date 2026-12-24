import { useState } from 'react'
import { HOME } from '@/lib/routes'
import { Navigate } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { CircleDollarSign, Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, Card, CardBody, EmptyState, ErrorState, PageHeader, Skeleton, Tabs } from '@/components/ui'
import { FunnelBoard } from '@/components/boards/FunnelBoard'
import { AttributionPanel } from '@/components/tracking/AttributionPanel'
import { HealthPanel } from '@/components/tracking/HealthPanel'
import { LinkCard } from '@/components/tracking/LinkCard'
import { CampaignBoard } from '@/components/tracking/CampaignBoard'
import { WhatsappMetricsPanel } from '@/components/tracking/WhatsappMetricsPanel'
import { ApprovedHostsPanel } from '@/components/tracking/ApprovedHostsPanel'
import { LinkDrawer } from '@/components/tracking/LinkDrawer'
import { QrCenter } from '@/components/tracking/QrCenter'
import { DestinationsPanel } from '@/components/tracking/DestinationsPanel'
import { FormsPanel } from '@/components/tracking/FormsPanel'
import { LinkAnalyticsDrawer } from '@/components/tracking/LinkAnalyticsDrawer'
import { LinkWizard } from '@/components/tracking/LinkWizard'
import { QrDialog } from '@/components/tracking/QrDialog'
import { fetchLinks, fetchOrigins, type Channel, type TrackingLink } from '@/features/tracking'
import { linkablePlatforms } from '@/lib/trackingOrigins'
import { useNavigate } from 'react-router-dom'
import { formatMoneyCompact } from '@/lib/format'
import { can, entitled, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

const TABS = ['links', 'forms', 'qr', 'health', 'attribution', 'destinations'] as const
type Tab = (typeof TABS)[number]

/**
 * Tracking: the links a workspace hands out, and who gets the credit for what they bring.
 *
 * One screen rather than three, because the questions are one question — "which of the things we
 * put out into the world made this customer?" — asked of links, of the leads they became, and of
 * the money those leads turned into.
 */
export function TrackingPage() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const canEdit = can.has(user, 'tracking.create')
  const canSee = can.has(user, 'tracking.view')
  // How platforms are doing and who gets the credit are analyses: they take the reports permission.
  const analytics = can.viewReports(user)
  // Forms are the landing pages' questions and destinations are where events go: the manager's side of tracking, not a broker's.
  const subscription = useAuth((s) => s.subscription)
  // And each tab is a feature the plan includes or does not; the server refuses the data of one it does not.
  const FEATURE: Record<Tab, Parameters<typeof entitled>[1]> = { links: 'tracking_hub', qr: 'tracking_hub', health: 'tracking_hub', forms: 'advanced_forms', attribution: 'attribution', destinations: 'api' }
  const hasLinks = entitled(subscription, 'tracking_hub')
  const tabs = TABS.filter((key) => entitled(subscription, FEATURE[key]) && (key === 'links' || key === 'qr' || (key === 'forms' ? analytics || canEdit : key === 'destinations' ? canEdit : analytics)))

  const [tab, setTab] = useState<Tab>(tabs[0] ?? 'links')
  const [days, setDays] = useState(30)
  const [openId, setOpenId] = useState<string | null>(null)
  const [drawer, setDrawer] = useState(false)
  const [qr, setQr] = useState<TrackingLink | null>(null)
  const [wizard, setWizard] = useState(false)
  const [wizardChannel, setWizardChannel] = useState<Channel | null>(null)
  const navigate = useNavigate()
  const [analyticsId, setAnalyticsId] = useState<string | null>(null)
  const [view, setView] = useState<'links' | 'campaigns'>('links')

  const { data, isLoading, isError, error, refetch } = useQuery({ queryKey: ['tracking-links', days], queryFn: () => fetchLinks(days), enabled: canSee && hasLinks })

  // The ad sources that actually brought leads: each one is a single press away from its first link.
  const origins = useQuery({ queryKey: ['tracking-origins', 30], queryFn: () => fetchOrigins(30), enabled: canSee && hasLinks && analytics, staleTime: 60_000 })
  const quick = linkablePlatforms(origins.data?.platforms ?? [])
  const openWizard = (channel: Channel | null = null) => { setWizardChannel(channel); setWizard(true) }

  // Money and attribution: the people who may read reports, as in the navigation and the API.
  if (!canSee) return <Navigate to={HOME} replace />

  const links = data?.links ?? []
  const hasStats = links.length > 0
  const sum = (key: 'clicks' | 'visitors' | 'leads' | 'won' | 'revenue') => links.reduce((n, l) => n + (l.stats[key] ?? 0), 0)

  const copy = async (url: string) => {
    try {
      await navigator.clipboard.writeText(url)
      toast(t('tracking.copied'), 'success')
    } catch {
      toast(url, 'info')
    }
  }

  return (
    <>
      <PageHeader
        title={t('tracking.title')}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <OptionChips
              label={t('common.date')}
              testId="tracking-range"
              value={String(days)}
              onChange={(v) => setDays(Number(v))}
              options={[7, 30, 90].map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))}
            />
            {canEdit && (
              <Button icon={<Plus className="size-4" />} onClick={() => openWizard()} data-testid="new-link">{t('tracking.new')}</Button>
            )}
          </div>
        }
      />

      <Tabs testId="tracking-tabs" value={tab} onChange={setTab} items={tabs.map((key) => ({ key, label: t(`tracking.tabs.${key}`) }))} />

      <div className="mt-3 space-y-3">
        {tab === 'links' && (
          <>
            <Card data-testid="tracking-kpis">
              <CardBody className="space-y-3">
                {/* Click, visit, lead, deal: the same funnel as everywhere, from the links' own counts. */}
                <FunnelBoard
                  testId="tracking-funnel"
                  stages={([['clicks', 'tk-clicks-value'], ['visitors', 'tk-visitors-value'], ['leads', 'tk-leads-value'], ['won', 'tk-won-value']] as const).map(([key, valueTestId]) => ({
                    key, valueTestId, label: t(`tracking.stat.${key}`), count: hasStats ? sum(key) : null,
                  }))}
                />
                {can.has(user, 'revenue.view') && (
                  <div className="flex min-w-0 items-center gap-2 rounded-xl bg-[var(--color-chrome-fill)] px-3 py-2" data-testid="tk-revenue" title={t('tracking.stat.revenue')}>
                    <CircleDollarSign className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
                    <span className="t-caption min-w-0 truncate">{t('tracking.stat.revenue')}</span>
                    <span className="ms-auto font-bold tabular-nums" dir="ltr" data-testid="tk-revenue-value">{hasStats ? formatMoneyCompact(sum('revenue'), 'SAR', i18n.language) : '—'}</span>
                  </div>
                )}
              </CardBody>
            </Card>

            {isLoading ? <Skeleton className="h-48" /> : isError ? (
              <ErrorState message={error instanceof Error ? error.message : undefined} onRetry={() => void refetch()} />
            ) : links.length === 0 ? (
              <EmptyState title={t('tracking.emptyTitle')} body={t('tracking.emptyBody')} actions={canEdit ? (
                <div className="flex flex-wrap justify-center gap-2" data-testid="quick-links">
                  {quick.length > 0 ? quick.map((q) => (
                    <Button key={q.platform} variant="secondary" icon={<Plus className="size-4" />} onClick={() => openWizard(q.channel)} data-testid={`quick-link-${q.platform}`}>
                      {t('tracking.quick.one', { platform: t(`tracking.platforms.${q.platform}`) })} · {t('tracking.quick.leads', { count: q.leads })}
                    </Button>
                  )) : <Button icon={<Plus className="size-4" />} onClick={() => openWizard()} data-testid="quick-link-any">{t('tracking.new')}</Button>}
                </div>
              ) : undefined} />
            ) : (
              <>
                {(data?.campaigns?.length ?? 0) > 0 && (
                  <OptionChips label={t('linkCentre.board.title')} testId="links-view" value={view} onChange={(k) => setView(k as 'links' | 'campaigns')} options={[{ key: 'links', label: t('linkCentre.board.view.links') }, { key: 'campaigns', label: t('linkCentre.board.view.campaigns') }]} />
                )}
                {view === 'campaigns' && data?.campaigns ? (
                  <CampaignBoard rows={data.campaigns} links={links} onOpen={(id) => { setOpenId(id); setDrawer(true) }} onCopy={(url) => void copy(url)} onQr={setQr} onAnalytics={setAnalyticsId} />
                ) : (
                  <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3" data-testid="link-list">
                    {links.map((link) => (
                      <LinkCard key={link.id} link={link} onOpen={() => { setOpenId(link.id); setDrawer(true) }} onCopy={() => void copy(link.url)} onQr={() => setQr(link)} onAnalytics={() => setAnalyticsId(link.id)} />
                    ))}
                  </ul>
                )}
                <WhatsappMetricsPanel days={days} canSimulate={canEdit} />
                <ApprovedHostsPanel canEdit={canEdit} />
              </>
            )}
          </>
        )}

        {tab === 'forms' && <FormsPanel canEdit={can.has(user, 'tracking.create')} />}
        {tab === 'destinations' && <DestinationsPanel canEdit={can.has(user, 'tracking.create')} />}
        {tab === 'qr' && (isLoading ? <Skeleton className="h-48" /> : <QrCenter links={links} onOpen={(id) => { setOpenId(id); setDrawer(true) }} />)}

        {tab === 'health' && <HealthPanel onGo={setTab} canEdit={canEdit} onCreateLink={openWizard} onReconnect={() => navigate('/integrations')} />}
        {tab === 'attribution' && <AttributionPanel days={days} />}
      </div>

      <QrDialog link={qr} onClose={() => setQr(null)} />
      <LinkWizard open={wizard} preset={wizardChannel ? { channel: wizardChannel } : undefined} onClose={() => setWizard(false)} onAnalytics={(l) => { setWizard(false); setAnalyticsId(l.id) }} onQr={setQr} />
      <LinkAnalyticsDrawer linkId={analyticsId} onClose={() => setAnalyticsId(null)} />
      <LinkDrawer open={drawer} linkId={openId} canEdit={canEdit} onClose={() => setDrawer(false)} />
    </>
  )
}
