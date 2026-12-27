import { useState } from 'react'
import { HOME } from '@/lib/routes'
import { RouteBlocked } from '@/components/auth/RouteBlocked'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, ErrorState, PageHeader, Skeleton, Tabs } from '@/components/ui'
import { AttributionPanel } from '@/components/tracking/AttributionPanel'
import { HealthPanel } from '@/components/tracking/HealthPanel'
import { LinksBoard } from '@/components/tracking/LinksBoard'
import { QuickLink } from '@/components/tracking/QuickLink'
import type { LinkCardActions } from '@/components/tracking/LinkStateCard'
import { useApiError } from '@/hooks/useApiError'
import { WhatsappMetricsPanel } from '@/components/tracking/WhatsappMetricsPanel'
import { ApprovedHostsPanel } from '@/components/tracking/ApprovedHostsPanel'
import { LinkDrawer } from '@/components/tracking/LinkDrawer'
import { QrCenter } from '@/components/tracking/QrCenter'
import { DestinationsPanel } from '@/components/tracking/DestinationsPanel'
import { FormsPanel } from '@/components/tracking/FormsPanel'
import { LinkAnalyticsDrawer } from '@/components/tracking/LinkAnalyticsDrawer'
import { LinkWizard } from '@/components/tracking/LinkWizard'
import { QrDialog } from '@/components/tracking/QrDialog'
import { fetchLinks, fetchOrigins, testLink, updateLink, type Channel, type TrackingLink } from '@/features/tracking'
import { linkablePlatforms } from '@/lib/trackingOrigins'
import { useNavigate } from 'react-router-dom'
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
  const { t } = useTranslation()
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
  const [face, setFace] = useState<'links' | 'whatsapp' | 'hosts'>('links')
  const [openId, setOpenId] = useState<string | null>(null)
  const [drawer, setDrawer] = useState(false)
  const [qr, setQr] = useState<TrackingLink | null>(null)
  const [wizard, setWizard] = useState(false)
  const [wizardChannel, setWizardChannel] = useState<Channel | null>(null)
  const [wizardName, setWizardName] = useState<string | undefined>()
  const navigate = useNavigate()
  const [analyticsId, setAnalyticsId] = useState<string | null>(null)

  const { data, isLoading, isError, error, refetch } = useQuery({ queryKey: ['tracking-links', days], queryFn: () => fetchLinks(days), enabled: canSee && hasLinks })

  // The ad sources that actually brought leads: each one is a single press away from its first link.
  const origins = useQuery({ queryKey: ['tracking-origins', 30], queryFn: () => fetchOrigins(30), enabled: canSee && hasLinks && analytics, staleTime: 60_000 })
  const quick = linkablePlatforms(origins.data?.platforms ?? [])
  const openWizard = (channel: Channel | null = null, name?: string) => { setWizardChannel(channel); setWizardName(name); setWizard(true) }
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const refreshLinks = () => { void queryClient.invalidateQueries({ queryKey: ['tracking-links'] }); void queryClient.invalidateQueries({ queryKey: ['tracking-centre'] }) }
  const test = useMutation({
    mutationFn: (id: string) => testLink(id),
    onSuccess: ({ test: result }) => { if (result.open_url) window.open(result.open_url, '_blank', 'noopener,noreferrer'); else toast(t('linkCentre.test.blocked'), 'error') },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const toggle = useMutation({
    mutationFn: (l: TrackingLink) => updateLink(l.id, { is_active: !l.is_active }),
    onSuccess: () => { refreshLinks(); toast(t('common.saved'), 'success') },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // Money and attribution: the people who may read reports, as in the navigation and the API.
  if (!canSee) return <RouteBlocked from="/tracking" to={HOME} />

  const links = data?.links ?? []

  const actionsFor = (link: TrackingLink): LinkCardActions => ({
    onCopy: () => void copy(link.url), onQr: () => setQr(link), onAnalytics: () => setAnalyticsId(link.id),
    onEdit: () => { setOpenId(link.id); setDrawer(true) }, onTest: () => test.mutate(link.id), onToggle: () => toggle.mutate(link),
  })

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
          isLoading ? <Skeleton className="h-48" /> : isError ? (
            <ErrorState message={error instanceof Error ? error.message : undefined} onRetry={() => void refetch()} />
          ) : (
            <>
              <OptionChips
                label={t('tracking.title')}
                testId="tracking-face"
                className="sm:hidden"
                value={face}
                onChange={(k) => setFace(k as 'links' | 'whatsapp' | 'hosts')}
                options={[{ key: 'links', label: t('tracking.tabs.links') }, { key: 'whatsapp', label: t('linkCentre.wam.title') }, { key: 'hosts', label: t('linkCentre.host.title') }]}
              />
              <div className={face !== 'links' ? 'max-sm:hidden' : undefined}>
              <LinksBoard
                onCreateFor={(ch) => openWizard(ch as Channel)}
                links={links}
                campaigns={data?.campaigns}
                days={days}
                canMoney={can.has(user, 'revenue.view')}
                canEdit={canEdit}
                actionsFor={actionsFor}
                onOpenAnalytics={setAnalyticsId}
                quick={canEdit ? <QuickLink onMore={(p) => openWizard(p.channel, p.name)} onMade={(l) => setAnalyticsId(l.id)} /> : undefined}
              />
              </div>
              {links.length === 0 && quick.length > 0 && canEdit && (
                <div className="flex flex-wrap justify-center gap-2" data-testid="quick-links">
                  {quick.map((q) => (
                    <Button key={q.platform} variant="secondary" icon={<Plus className="size-4" />} onClick={() => openWizard(q.channel)} data-testid={`quick-link-${q.platform}`}>
                      {t('tracking.quick.one', { platform: t(`tracking.platforms.${q.platform}`) })} · {t('tracking.quick.leads', { count: q.leads })}
                    </Button>
                  ))}
                </div>
              )}
              <div className={face !== 'whatsapp' ? 'max-sm:hidden' : undefined}><WhatsappMetricsPanel days={days} canSimulate={canEdit} /></div>
              <div className={face !== 'hosts' ? 'max-sm:hidden' : undefined}><ApprovedHostsPanel canEdit={canEdit} /></div>
            </>
          )
        )}

        {tab === 'forms' && <FormsPanel canEdit={can.has(user, 'tracking.create')} />}
        {tab === 'destinations' && <DestinationsPanel canEdit={can.has(user, 'tracking.create')} />}
        {tab === 'qr' && (isLoading ? <Skeleton className="h-48" /> : <QrCenter links={links} onOpen={(id) => { setOpenId(id); setDrawer(true) }} />)}

        {tab === 'health' && <HealthPanel onGo={setTab} canEdit={canEdit} onCreateLink={openWizard} onReconnect={() => navigate('/integrations')} />}
        {tab === 'attribution' && <AttributionPanel days={days} />}
      </div>

      <QrDialog link={qr} onClose={() => setQr(null)} />
      <LinkWizard open={wizard} preset={wizardChannel ? { channel: wizardChannel, ...(wizardName ? { name: wizardName } : {}) } : undefined} onClose={() => setWizard(false)} onAnalytics={(l) => { setWizard(false); setAnalyticsId(l.id) }} onQr={setQr} />
      <LinkAnalyticsDrawer linkId={analyticsId} onClose={() => setAnalyticsId(null)} />
      <LinkDrawer open={drawer} linkId={openId} canEdit={canEdit} onClose={() => setDrawer(false)} />
    </>
  )
}
