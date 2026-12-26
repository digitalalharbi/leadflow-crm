import { useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FileUp, History, KeyRound, Rocket, Sparkles } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { AttributionBoard } from '@/components/integrations/command/AttributionBoard'
import { ChannelBoard } from '@/components/integrations/command/ChannelBoard'
import { NonAdSourceChips } from '@/components/integrations/NonAdSourceChips'
import { ChannelDrawer } from '@/components/integrations/command/ChannelDrawer'
import { CommandHeader, type HeaderTarget } from '@/components/integrations/command/CommandHeader'
import { ConnectWizard, type WizardStep } from '@/components/integrations/command/ConnectWizard'
import { FailuresDrawer } from '@/components/integrations/command/FailuresDrawer'
import { ImportModal } from '@/components/integrations/command/ImportModal'
import { IntakeDrawer } from '@/components/integrations/command/IntakeDrawer'
import { SyncLog } from '@/components/integrations/command/SyncLog'
import { useChannelActions } from '@/components/integrations/command/useChannelActions'
import { ConversionHealthPanel } from '@/components/integrations/ConversionHealthPanel'
import { OutcomeLedger } from '@/components/integrations/OutcomeLedger'
import { UnmappedFormsBoard } from '@/components/integrations/UnmappedFormsBoard'
import { Button, ErrorState, PageHeader, Skeleton, Tabs } from '@/components/ui'
import type { ConnState } from '@/features/connState'
import type { AdPlatformKey } from '@/features/campaigns'
import { AD_KEYS, categoryOfRequest, summarize } from '@/features/integrationCommand'
import { hubFailuresQuery, hubQueryFor, type HubChannel } from '@/features/integrationHub'
import { fetchIngestion } from '@/features/ingestion'
import { startMetaAuthorization } from '@/features/meta'
import { projectListQuery } from '@/features/leads'
import { FilterChips } from '@/components/boards/FilterChips'
import { unmappedFormsQuery } from '@/features/leadSources'
import { useApiError } from '@/hooks/useApiError'
import { useStalled } from '@/hooks/useStalled'
import { apiPost } from '@/lib/api'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

const VIEWS = ['channels', 'attribution', 'feedback'] as const
type View = (typeof VIEWS)[number]
const DAYS = 30

/**
 * The delivery command centre: is the intake ready, which channels are connected AND receiving, when something last got in, how much
 * came in, and what needs a person, then one card per channel with its one action. Details live in drawers; the attempt log is a side
 * panel that stays shut until asked for; where leads came from is the second tab. Nothing on this page is a form of keys: ad platforms
 * connect by approving on the platform, and a platform whose app the owner has not registered says so and offers nothing to press.
 * Everything it reads is the existing server surface (hub, failures, ingestion, coverage); a failed read is named by category.
 */
export function IntegrationsPage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const user = useAuth((s) => s.user)
  const demoMode = useAuth((s) => s.demoMode)
  const manage = can.manageIntegrations(user)
  const [params, setParams] = useSearchParams()
  const project = params.get('project')
  const projects = useQuery({ ...projectListQuery, enabled: manage })
  const setProject = (id: string) => { const next = new URLSearchParams(params); if (id) next.set('project', id); else next.delete('project'); setParams(next, { replace: true }) }

  const [view, setView] = useState<View>(() => (params.get('view') === 'attribution' ? 'attribution' : 'channels'))
  const [state, setState] = useState<ConnState | ''>('')
  const [header, setHeader] = useState<HeaderTarget | null>(null)
  const [detail, setDetail] = useState<HubChannel | null>(null)
  const [wizard, setWizard] = useState<{ platform: AdPlatformKey; at: WizardStep } | null>(null)
  const [failuresFor, setFailuresFor] = useState<string | null>(null)
  const [logOpen, setLogOpen] = useState(false)
  const [intakeOpen, setIntakeOpen] = useState(false)
  const [importOpen, setImportOpen] = useState(() => params.get('import') === '1')

  const hub = useQuery(hubQueryFor(project))
  const failures = useQuery(hubFailuresQuery)
  const unmapped = useQuery(unmappedFormsQuery)
  const intake = useQuery({ queryKey: ['ingestion', DAYS], queryFn: () => fetchIngestion(DAYS), staleTime: 60_000 })
  const stalled = useStalled(hub.isLoading)
  const actions = useChannelActions(failures.data?.failures ?? [])

  /* Back from a consent screen (Google, Gmail/Outlook, an ad platform, Meta): open the place it belongs to, say how it went, clean the address. */
  useEffect(() => {
    const next = new URLSearchParams(params)
    let changed = false
    const done = (keys: string[]) => { keys.forEach((k) => next.delete(k)); changed = true }
    const channels = hub.data?.channels

    if (params.get('google')) {
      if (params.get('google') === 'connected') { toast(t('sheets.googleConnected'), 'success'); void queryClient.invalidateQueries({ queryKey: ['sheets'] }) }
      else toast(t(`sheets.googleError.${params.get('reason') ?? 'refused'}`, { defaultValue: t('sheets.googleError.refused') }), 'error')
      const sheets = channels?.find((c) => c.key === 'google_sheets')
      if (sheets) setDetail(sheets)
      done(['google', 'reason'])
    }
    if (params.get('mailbox') && params.get('result')) {
      if (params.get('result') === 'connected') toast(t('mailbox.connectedMsg'), 'success')
      else toast(t(`mailbox.error.${params.get('reason') ?? 'refused'}`, { defaultValue: t('mailbox.error.refused') }), 'error')
      void queryClient.invalidateQueries({ queryKey: ['mailbox'] })
      void queryClient.invalidateQueries({ queryKey: ['integration-hub'] })
      const mailbox = channels?.find((c) => c.key === 'mailbox')
      if (mailbox) setDetail(mailbox)
      done(['mailbox', 'result', 'reason'])
    }
    if (params.get('ads')) {
      const platform = params.get('platform') ?? ''
      const ok = params.get('ads') === 'connected'
      const name = t(`platforms.${platform}`, { defaultValue: platform })
      toast(ok ? t('adConnections.approved', { platform: name }) : t(`adConnections.approveError.${params.get('ads')}`, { platform: name, defaultValue: t('adConnections.approveFailed', { platform: name }) }), ok ? 'success' : 'error')
      if (ok && AD_KEYS.includes(platform)) setWizard({ platform: platform as AdPlatformKey, at: 'accounts' })
      void queryClient.invalidateQueries({ queryKey: ['integration-hub'] })
      done(['ads', 'platform', 'view'])
    }
    if (params.get('meta')) {
      if (params.get('meta') === 'connected') toast(t('integrations.metaConnected'), 'success')
      else toast(t(`integrations.metaError.${params.get('reason') ?? 'refused'}`, { defaultValue: t('integrations.metaError.refused') }), 'error')
      void queryClient.invalidateQueries({ queryKey: ['integration-hub'] })
      done(['meta', 'reason'])
    }
    // A one-step fix from elsewhere (the home screen's failing or silent source): open that channel's own drawer, then clean the address.
    const open = params.get('open')
    if (open && channels) {
      const target = open === 'api' ? ({ key: 'api' } as HubChannel) : channels.find((c) => c.key === open)
      if (target) setDetail(target)
      done(['open'])
    }
    if (changed) setParams(next, { replace: true })
  }, [params, setParams, toast, t, queryClient, hub.data])

  const authorizeMeta = useMutation({
    mutationFn: startMetaAuthorization,
    onSuccess: ({ url }) => { window.location.href = url },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // Sales-demo helper: pushes a lead through the real intake so a prospect watches it arrive. Exists only outside production.
  const simulate = useMutation({
    mutationFn: () => apiPost<{ leads: Array<{ campaign_name: string }> }>('/demo/simulate-lead', {}),
    onSuccess: (result) => {
      toast(t('integrations.simulated', { campaign: result.leads[0]?.campaign_name ?? '' }), 'success')
      for (const key of ['leads', 'dashboard', 'webhook-logs', 'pipeline', 'integration-hub']) void queryClient.invalidateQueries({ queryKey: [key] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  /* With a project chosen, each card counts what that project received through it (a dash when nothing), and the header counts the same. */
  const projectIntake = hub.data?.project ?? null
  const channels = useMemo(
    () => (projectIntake ? hub.data?.channels.map((c) => ({ ...c, rows_in: (projectIntake.by_channel[c.key] ?? 0) > 0 ? projectIntake.by_channel[c.key] : null })) : hub.data?.channels),
    [hub.data, projectIntake],
  )
  const summary = useMemo(() => channels ? summarize(channels, {
    received: projectIntake ? projectIntake.total : channels.some((c) => c.status === 'connected') ? (hub.data?.summary?.received ?? null) : null,
    lastReceivedAt: hub.data?.summary?.last_received_at ?? null,
  }, unmapped.data?.total ?? 0, hub.data?.command?.waiting_owner ?? null) : null, [channels, hub.data, projectIntake, unmapped.data])

  function connect(channel: HubChannel) {
    if (AD_KEYS.includes(channel.key)) return setWizard({ platform: channel.key as AdPlatformKey, at: 'approve' })
    if (channel.key === 'meta') return authorizeMeta.mutate()
    setDetail(channel)
  }

  function openHeader(target: HeaderTarget) {
    setHeader(target)
    if (target === 'last') setLogOpen(true)
    else if (target === 'received') setIntakeOpen(true)
    else if (target === 'attention') setFailuresFor('')
    else if (target === 'connected') { setView('channels'); setState((s) => (s === 'connected' ? '' : 'connected')) }
    else { setView('attribution') }
  }

  const closeAll = () => { setHeader(null) }

  return (
    <>
      <PageHeader
        title={t('icmd.title')}
        actions={
          <>
            {demoMode && <Button variant="outline" icon={<Sparkles className="size-4" />} loading={simulate.isPending} onClick={() => simulate.mutate()} title={t('integrations.simulateHint')} data-testid="simulate-lead">{t('integrations.simulate')}</Button>}
            <Button variant="outline" icon={<History className="size-4" />} onClick={() => setLogOpen(true)} data-testid="open-sync-log">{t('icmd.log.open')}</Button>
            {manage && <Button variant="outline" icon={<FileUp className="size-4" />} onClick={() => setImportOpen(true)}>{t('integrations.importCsv')}</Button>}
            {manage && <Button variant="outline" icon={<KeyRound className="size-4" />} onClick={() => setDetail({ key: 'api' } as HubChannel)} data-testid="open-api">{t('integrations.view.api')}</Button>}
            <Link to="/readiness" data-testid="open-readiness"><Button variant="ghost" icon={<Rocket className="size-4" />}>{t('nav.readiness')}</Button></Link>
          </>
        }
      />

      {hub.isError || (stalled && !channels) ? (
        <ErrorState
          className="py-10"
          message={`${t(`icmd.cat.${hub.isError ? categoryOfRequest(hub.error) : 'timeout'}`)} — ${hub.isError ? translateError(hub.error) : t('automation.slow')}`}
          onRetry={() => void hub.refetch()}
        />
      ) : !channels || !summary ? (
        <div className="space-y-2"><Skeleton className="h-16" /><Skeleton className="h-56" /></div>
      ) : (
        <div className="space-y-3">
          {(projects.data?.length ?? 0) > 1 && (
            <FilterChips label={t('icmd.project.label')} allLabel={t('icmd.project.all')} value={project ?? ''} onChange={setProject} testId="project-filter"
              options={(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))} />
          )}
          <CommandHeader summary={summary} days={DAYS} onOpen={openHeader} active={header} />
          <Tabs testId="integrations-tabs" value={view} onChange={(v) => setView(v as View)} items={[{ key: 'channels', label: t('icmd.tab.channels') }, { key: 'attribution', label: t('icmd.tab.attribution') }, ...(manage ? [{ key: 'feedback', label: t('icmd.tab.feedback') }] : [])]} />

          {view === 'channels' ? (
            <>
              <ChannelBoard
                channels={channels}
                failures={failures.data?.failures ?? []}
                manage={manage}
                busy={actions.pending}
                state={state}
                onState={setState}
                onAct={actions.run}
                onConnect={connect}
                onOpen={setDetail}
                onFailures={(c) => setFailuresFor(c.key)}
                onPause={actions.pause}
              />
              <NonAdSourceChips />
              {manage && <UnmappedFormsBoard />}
            </>
          ) : view === 'feedback' ? (
            <div className="space-y-3" data-testid="integration-feedback"><ConversionHealthPanel /><OutcomeLedger /></div>
          ) : (
            <AttributionBoard days={DAYS} projectId={project} duplicates={intake.data?.summary.duplicates ?? null} />
          )}
        </div>
      )}

      <ChannelDrawer channel={detail} projectId={project} onClose={() => setDetail(null)} onImport={() => { setDetail(null); setImportOpen(true) }} />
      {wizard && <ConnectWizard platform={wizard.platform} startAt={wizard.at} projectId={project} onClose={() => { setWizard(null); void queryClient.invalidateQueries({ queryKey: ['integration-hub'] }) }} />}
      <FailuresDrawer
        open={failuresFor !== null}
        channel={failuresFor ?? ''}
        channelNames={(channels ?? []).map((c) => ({ key: c.key, name: t(`health.name.${c.key}`, { defaultValue: c.key }) }))}
        failures={failures.data?.failures ?? []}
        loading={failures.isLoading}
        error={failures.isError}
        pending={actions.retrying}
        onChannel={setFailuresFor}
        onClose={() => { setFailuresFor(null); closeAll() }}
        onRetry={actions.retry}
      />
      <SyncLog open={logOpen} onClose={() => { setLogOpen(false); closeAll() }} />
      <IntakeDrawer open={intakeOpen} days={DAYS} onClose={() => { setIntakeOpen(false); closeAll() }} />
      <ImportModal open={importOpen} onClose={() => setImportOpen(false)} projectFromLink={project} />
    </>
  )
}
