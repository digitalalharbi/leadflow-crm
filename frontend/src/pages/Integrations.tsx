import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Check, FileUp, Sparkles, Upload, Rocket,
} from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards/FilterChips'
import { ApiKeysCard } from '@/components/integrations/ApiKeysCard'
import { WebhooksCard } from '@/components/integrations/WebhooksCard'
import { CallSettingsCard } from '@/components/integrations/CallSettingsCard'
import { AdConnectionsPanel } from '@/components/integrations/AdConnectionsPanel'
import { IntegrationHub } from '@/components/integrations/IntegrationHub'
import { SyncHealthBoard } from '@/components/integrations/SyncHealthBoard'
import { UnmappedFormsBoard } from '@/components/integrations/UnmappedFormsBoard'
import { SyncHistory } from '@/components/integrations/SyncHistory'
import { SheetSources } from '@/components/integrations/SheetSources'
import { projectListQuery } from '@/features/leads'
import { startMetaAuthorization } from '@/features/meta'
import { apiDelete, apiGet, apiPatch, apiPost, http } from '@/lib/api'
import { can, useAuth, useEntitled } from '@/stores/auth'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { formatDateTime, formatNumber } from '@/lib/format'
import {
  Badge, Button, Card, CardHeader, Drawer, EmptyState, ErrorState,
  Modal, PageHeader, ChoiceSelect, Skeleton, Table, TableWrap, Td, Th, Tr, Tabs,
} from '@/components/ui'
import type { IntegrationCard, SyncResult } from '@/types/api'
import { MessageTemplates } from '@/components/whatsapp/MessageTemplates'
import { WhatsappSettingsCard } from '@/components/whatsapp/WhatsappSettingsCard'
import { EmailSettingsCard } from '@/components/email/EmailSettingsCard'
import { MailboxCard } from '@/components/email/MailboxCard'
import { ChartCard, IngestionChart, IngestionSources } from '@/components/charts'
import { fetchIngestion } from '@/features/ingestion'
import { useHealthRows } from '@/components/integrations/IntegrationStatusStrip'
import { SourceCard, CopyButton, type SourceCardActions } from '@/components/integrations/SourceCard'
import { Hint } from '@/components/boards/Hint'


const VIEWS = ['sources', 'sheets', 'ads', 'channels', 'api', 'webhooks'] as const
type View = (typeof VIEWS)[number]

export function IntegrationsPage() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const whatsappOn = useEntitled('whatsapp')

  const [secret, setSecret] = useState<{ url: string; secret: string } | null>(null)
  const [importOpen, setImportOpen] = useState(() => new URLSearchParams(window.location.search).get('import') === '1')
  const [view, setView] = useState<View>(() => {
    const wanted = new URLSearchParams(window.location.search).get('view')
    return (VIEWS as readonly string[]).includes(wanted ?? '') ? (wanted as View) : 'sources'
  })
  /** Detail starts closed: the grid above is the answer, this is the evidence. */
  const [detailOpen, setDetailOpen] = useState(false)
  const demoMode = useAuth((s) => s.demoMode)
  const user = useAuth((s) => s.user)
  const { data: health } = useHealthRows()
  const healthByKey = new Map((health?.integrations ?? []).map((row) => [row.key, row]))

  /*
   * What came back from Google.
   *
   * The consent screen is on Google's domain and the callback lands on the
   * API, so the only way the answer reaches the interface is in this query
   * string. Read once and then removed, so a refresh does not re-announce a
   * connection somebody made ten minutes ago.
   */
  const [params, setParams] = useSearchParams()
  const googleResult = params.get('google')

  useEffect(() => {
    if (!googleResult) return

    setView('sheets')

    if (googleResult === 'connected') {
      toast(t('sheets.googleConnected'), 'success')
      void queryClient.invalidateQueries({ queryKey: ['sheets'] })
    } else {
      const reason = params.get('reason') ?? 'refused'

      // The reason is named, because the three that matter are three different
      // people's jobs: ours, the customer's, and nobody's.
      toast(t(`sheets.googleError.${reason}`, { defaultValue: t('sheets.googleError.refused') }), 'error')
    }

    const next = new URLSearchParams(params)

    next.delete('google')
    next.delete('reason')
    setParams(next, { replace: true })
  }, [googleResult, params, setParams, toast, t, queryClient])

  // Back from Gmail or Outlook's approval screen: open the channels, say how it went, and clean the address.
  const mailboxResult = params.get('result')
  const mailboxProvider = params.get('mailbox')

  useEffect(() => {
    if (!mailboxProvider || !mailboxResult) return

    setView('channels')

    if (mailboxResult === 'connected') {
      toast(t('mailbox.connectedMsg'), 'success')
    } else {
      const reason = params.get('reason') ?? 'refused'
      toast(t(`mailbox.error.${reason}`, { defaultValue: t('mailbox.error.refused') }), 'error')
    }

    void queryClient.invalidateQueries({ queryKey: ['mailbox'] })
    void queryClient.invalidateQueries({ queryKey: ['integration-health'] })

    const next = new URLSearchParams(params)
    next.delete('mailbox')
    next.delete('result')
    next.delete('reason')
    setParams(next, { replace: true })
  }, [mailboxProvider, mailboxResult, params, setParams, toast, t, queryClient])

  /* What came back from Meta, announced once like Google's above. */
  // Back from an ad platform's approval screen: open the ad accounts, say how it went, and clean the address.
  const adsResult = params.get('ads')
  useEffect(() => {
    if (!adsResult) return
    const platform = t(`platforms.${params.get('platform') ?? ''}`, { defaultValue: params.get('platform') ?? '' })
    setView('ads')
    toast(t(adsResult === 'connected' ? 'adConnections.approved' : 'adConnections.approveFailed', { platform }), adsResult === 'connected' ? 'success' : 'error')
    const next = new URLSearchParams(params)
    for (const key of ['ads', 'platform', 'view']) next.delete(key)
    setParams(next, { replace: true })
  }, [adsResult, params, setParams, t, toast])

  const metaResult = params.get('meta')

  useEffect(() => {
    if (!metaResult) return

    if (metaResult === 'connected') {
      toast(t('integrations.metaConnected'), 'success')
      void queryClient.invalidateQueries({ queryKey: ['integrations'] })
    } else {
      const reason = params.get('reason') ?? 'refused'

      toast(t(`integrations.metaError.${reason}`, { defaultValue: t('integrations.metaError.refused') }), 'error')
    }

    const next = new URLSearchParams(params)

    next.delete('meta')
    next.delete('reason')
    setParams(next, { replace: true })
  }, [metaResult, params, setParams, toast, t, queryClient])

  /* Leaves the app on purpose, like Google's: a consent screen in a blocked tab silently does nothing. */
  const authorizeMeta = useMutation({
    mutationFn: startMetaAuthorization,
    onSuccess: ({ url }) => { window.location.href = url },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  /*
   * Sales-demo helper. Pushes a lead through the real ingestion pipeline so a
   * prospect watches it appear in the CRM, rather than being told it would.
   * The button only exists outside production; the route does too.
   */
  const simulate = useMutation({
    mutationFn: () =>
      apiPost<{ leads: Array<{ campaign_name: string }> }>('/demo/simulate-lead', {}),
    onSuccess: (result) => {
      const campaign = result.leads[0]?.campaign_name ?? ''
      toast(t('integrations.simulated', { campaign }), 'success')

      void queryClient.invalidateQueries({ queryKey: ['leads'] })
      void queryClient.invalidateQueries({ queryKey: ['dashboard'] })
      void queryClient.invalidateQueries({ queryKey: ['webhook-logs'] })
      void queryClient.invalidateQueries({ queryKey: ['pipeline'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const { data: cards, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['integrations'],
    queryFn: () => apiGet<{ integrations: IntegrationCard[] }>('/integrations').then((r) => r.integrations),
  })

  const { data: logs } = useQuery({
    queryKey: ['webhook-logs'],
    queryFn: () =>
      http
        .get('/webhook-logs', { params: { per_page: 10 } })
        .then((r) => r.data.data as {
          id: string; provider: string; status: string; error: string | null
          received_at: string; lead: { id: string; full_name: string } | null
        }[]),
  })

  const [logStatus, setLogStatus] = useState('')
  const [logProvider, setLogProvider] = useState('')
  const shownLogs = (logs ?? []).filter((l) => (!logStatus || l.status === logStatus) && (!logProvider || l.provider === logProvider))
  const [credentialsFor, setCredentialsFor] = useState<IntegrationCard | null>(null)
  const [syncResult, setSyncResult] = useState<{ provider: string; result: SyncResult } | null>(null)

  /**
   * Ask the source now, rather than waiting for the five-minute poll.
   *
   * Without it a workspace saves a token, sees nothing change, and cannot tell
   * a wrong token from a quiet afternoon — so the first thing anybody does is
   * paste it again.
   */
  /** The rows the last pull could not take in: their id and the reason, never their contents. */
  const failedIntegrationId = syncResult && syncResult.result.failed > 0
    ? cards?.find((c) => c.provider === syncResult.provider)?.integration?.id
    : undefined
  const failures = useQuery({
    queryKey: ['integration-failures', failedIntegrationId],
    queryFn: () =>
      apiGet<{ failures: Array<{ row_key: string; error: string; attempts: number }> }>(
        `/integrations/${failedIntegrationId}/failures`,
      ),
    enabled: Boolean(failedIntegrationId),
  })

  const sync = useMutation({
    mutationFn: (id: string) => apiPost<{ result: SyncResult }>(`/integrations/${id}/sync`, {}),
    onSuccess: (response, id) => {
      const card = cards?.find((c) => c.integration?.id === id)
      setSyncResult({ provider: card?.provider ?? '', result: response.result })
      void queryClient.invalidateQueries({ queryKey: ['integrations'] })
      void queryClient.invalidateQueries({ queryKey: ['ingestion', 30] })
    },
  })

  const history = useMutation({
    mutationFn: (id: string) => apiPost<{ queued: boolean }>(`/integrations/${id}/history`, {}),
    onSuccess: () => toast(t('integrations.historyQueued'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  /** Asks the source whether it answers. Reads only: nothing is imported and nothing on the integration changes. */
  const probe = useMutation({
    mutationFn: (id: string) => apiPost<{ ok: boolean; fetched: number; error: string | null }>(`/integrations/${id}/test`, {}),
  })

  const rotateEndpoint = useMutation({
    mutationFn: ({ id }: { id: string; url: string }) => apiPost<{ secret: string }>(`/webhook-endpoints/${id}/rotate`),
    onSuccess: (result, { url }) => setSecret({ url, secret: result.secret }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const disableEndpoint = useMutation({
    mutationFn: (id: string) => apiDelete(`/webhook-endpoints/${id}`),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['integrations'] }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const connect = useMutation({
    // Opened from a project's sources, a webhook's leads belong to that project.
    mutationFn: (provider: string) => apiPost<{ integration: { id: string } }>('/integrations', { provider, ...(projectFromLink() && provider === 'generic_webhook' ? { defaults: { project_id: projectFromLink() } } : {}) }),
    onSuccess: async (result, provider) => {
      // A webhook provider is useless without an endpoint, so issue one straight away.
      if (provider === 'generic_webhook' || provider === 'google_ads') {
        const endpoint = await apiPost<{ endpoint: { url: string }; secret: string }>(
          `/integrations/${result.integration.id}/webhooks`,
          {},
        )
        setSecret({ url: endpoint.endpoint.url, secret: endpoint.secret })
      }

      void queryClient.invalidateQueries({ queryKey: ['integrations'] })
      toast(t('integrations.savedMsg'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const actions: SourceCardActions = {
    connect: (provider) => connect.mutate(provider),
    connecting: (provider) => connect.isPending && connect.variables === provider,
    authorizeMeta: () => authorizeMeta.mutate(),
    authorizing: authorizeMeta.isPending,
    editCredentials: setCredentialsFor,
    sync: (id) => sync.mutate(id),
    syncing: (id) => sync.isPending && sync.variables === id,
    importHistory: (id) => history.mutate(id),
    importingHistory: (id) => history.isPending && history.variables === id,
    probe: (id) => probe.mutate(id),
    probing: (id) => probe.isPending && probe.variables === id,
    probeResult: probe.data && probe.variables ? { id: probe.variables, ...probe.data } : null,
    rotate: (id, url) => rotateEndpoint.mutate({ id, url }),
    disable: (id) => disableEndpoint.mutate(id),
  }

  /** Opens the place a source is set up, then brings that place into view once it has rendered. */
  function goTo(key: string) {
    const tab: View = ['whatsapp', 'email', 'mailbox', 'calls'].includes(key) ? 'channels'
      : key === 'google_sheets' ? 'sheets'
        : cards?.some((card) => card.provider === key) ? 'sources'
          : 'webhooks'
    setView(tab)
    const anchor = ['whatsapp', 'email', 'mailbox', 'calls'].includes(key) ? `settings-${key}` : `source-card-${key}`
    setTimeout(() => document.getElementById(anchor)?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 120)
  }

  const admin = can.manageIntegrations(user)

  const channelsSection = (
    <>
      {/* WhatsApp is the only integration a customer configures end to end, so it gets a full card. */}
      {whatsappOn && <div id="settings-whatsapp"><WhatsappSettingsCard /></div>}
      {admin && <div id="settings-mailbox"><MailboxCard /></div>}
      {admin && <div id="settings-email"><EmailSettingsCard /></div>}
      {admin && <div id="settings-calls"><CallSettingsCard /></div>}
      {/* What the workspace says, and which of it may open a conversation. */}
      {admin && <MessageTemplates />}
    </>
  )

  const apiSection = admin ? <ApiKeysCard /> : null

  const webhooksSection = (
    <>
      {/* Arrivals first: a form that stopped posting eleven days ago still shows a green badge and a valid secret. */}
      <IngestionCard />
      {admin && <UnmappedFormsBoard />}
      <SyncHealthBoard />
      <SyncHistory />
      {admin && <WebhooksCard />}
      <Card className="overflow-hidden" data-testid="webhook-logs">
        <CardHeader title={t('integrations.logs')} />
        {!logs || logs.length === 0 ? (
          <EmptyState title={t('integrations.noLogs')} className="py-10" />
        ) : (
          <>
          <div className="space-y-1.5 px-5 pb-2" data-testid="webhook-log-filters">
            <FilterChips label={t('integrations.result')} testId="log-status" allLabel={t('common.all')} value={logStatus} onChange={setLogStatus}
              options={[...new Set(logs.map((l) => l.status))].map((k) => ({ key: k, label: k, color: k === 'accepted' ? 'var(--color-status-won)' : k === 'duplicate' ? 'var(--color-status-new)' : 'var(--color-status-lost)' }))} />
            <FilterChips label={t('integrations.provider')} testId="log-provider" allLabel={t('common.all')} value={logProvider} onChange={setLogProvider}
              options={[...new Set(logs.map((l) => l.provider))].map((k) => ({ key: k, label: k }))} />
          </div>
          <TableWrap>
            <Table>
              <thead>
                <tr>
                  <Th>{t('integrations.receivedAt')}</Th>
                  <Th>{t('integrations.provider')}</Th>
                  <Th>{t('integrations.result')}</Th>
                  <Th>{t('integrations.lead')}</Th>
                </tr>
              </thead>
              <tbody>
                {shownLogs.map((log) => (
                  <Tr key={log.id}>
                    <Td className="whitespace-nowrap">{formatDateTime(log.received_at, i18n.language)}</Td>
                    <Td className="max-w-40 truncate" title={log.provider}>{log.provider}</Td>
                    <Td>
                      <Badge
                        tone={
                          log.status === 'accepted' ? 'success' : log.status === 'duplicate' ? 'info' : 'danger'
                        }
                      >
                        {log.status}
                      </Badge>
                      {log.error && (
                        <p className="mt-0.5 max-w-60 truncate text-[0.875rem] text-[var(--color-ink-muted)]">
                          {log.error}
                        </p>
                      )}
                    </Td>
                    <Td className="max-w-40 truncate" title={log.lead?.full_name}>{log.lead?.full_name ?? '—'}</Td>
                  </Tr>
                ))}
              </tbody>
            </Table>
          </TableWrap>
          </>
        )}
      </Card>

    </>
  )

  const tabs: { key: View; label: string }[] = [
    { key: 'sources', label: t('integrations.view.sources') },
    { key: 'sheets', label: t('integrations.view.sheets') },
    { key: 'ads', label: t('integrations.view.ads') },
    { key: 'channels', label: t('integrations.view.channels') },
    ...(admin ? [{ key: 'api' as View, label: t('integrations.view.api') }] : []),
    { key: 'webhooks', label: t('integrations.view.webhooks') },
  ]

  return (
    <>
      <PageHeader
        title={t('integrations.title')}
        subtitle={t('integrations.subtitle')}
        actions={
          <>
            {demoMode && (
              <Button
                variant="outline"
                icon={<Sparkles className="size-4" />}
                loading={simulate.isPending}
                onClick={() => simulate.mutate()}
                title={t('integrations.simulateHint')}
                data-testid="simulate-lead"
              >
                {simulate.isPending ? t('integrations.simulating') : t('integrations.simulate')}
              </Button>
            )}
            <Button variant="outline" icon={<FileUp className="size-4" />} onClick={() => setImportOpen(true)}>
              {t('integrations.importCsv')}
            </Button>
            {/* Readiness is the technical view of the same question this page answers for people. */}
            <Link to="/readiness" data-testid="open-readiness">
              <Button variant="ghost" icon={<Rocket className="size-4" />}>{t('nav.readiness')}</Button>
            </Link>
          </>
        }
      />

      <div className="mb-3">
        <Tabs testId="integrations-tabs" value={view} onChange={setView} items={tabs} />
      </div>

      {view === 'ads' && <AdConnectionsPanel />}

      {view === 'sheets' && <SheetSources onImportFile={() => setImportOpen(true)} />}

      {view === 'channels' && (
        <div className="space-y-3" data-testid="integrations-channels">
          {channelsSection}
          {!whatsappOn && !admin && <EmptyState title={t('integrations.hub.channelsAdminOnly')} />}
        </div>
      )}

      {view === 'api' && admin && <div className="space-y-3" data-testid="integrations-api">{apiSection}</div>}

      {view === 'webhooks' && <div className="space-y-3" data-testid="integrations-webhooks">{webhooksSection}</div>}

      {view === 'sources' && (
        <div className="space-y-3">
          {/* The command centre: every channel, its failures and the one thing to press. */}
          <IntegrationHub onConfigure={goTo} />

          {isError ? (
            <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>
          ) : isLoading ? (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {Array.from({ length: 6 }).map((_, i) => <Skeleton key={i} className="h-40" />)}
            </div>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-testid="source-cards">
              {cards?.map((card) => (
                <SourceCard key={card.provider} card={card} health={healthByKey.get(card.provider)} actions={actions} />
              ))}
            </div>
          )}

          {/* Every other tab's content on one scroll, for whoever wants to read the lot rather than switch. */}
          <div>
            <Button
              variant="ghost"
              size="sm"
              onClick={() => setDetailOpen((open) => !open)}
              data-testid="toggle-integration-detail"
              aria-expanded={detailOpen}
            >
              {detailOpen ? t('integrations.hideDetail') : t('integrations.showDetail')}
            </Button>
          </div>

          {detailOpen && (
            <div className="space-y-3" id="integration-detail" data-testid="integration-detail">
              {webhooksSection}
              {channelsSection}
              {apiSection}
            </div>
          )}
        </div>
      )}

      {/* The secret is shown exactly once; the dialog says so plainly. */}
      <CredentialsModal
        card={credentialsFor}
        onClose={() => setCredentialsFor(null)}
        onSaved={() => {
          setCredentialsFor(null)
          void queryClient.invalidateQueries({ queryKey: ['integrations'] })
          void queryClient.invalidateQueries({ queryKey: ['integration-health'] })
        }}
      />

      <Modal
        open={Boolean(syncResult)}
        onClose={() => setSyncResult(null)}
        title={t('integrations.syncResult')}
        footer={<Button onClick={() => setSyncResult(null)}>{t('common.close')}</Button>}
      >
        {syncResult && (
          <div className="space-y-3">
            <p className="t-small">
              {t(`platforms.${syncResult.provider}`, { defaultValue: syncResult.provider })}
            </p>

            {syncResult.result.error ? (
              /*
                The provider's own words, not ours. "Could not connect" sends an
                admin to their network; "(#190) access token expired" sends them
                to the one place that can fix it.
              */
              <p className="t-small rounded-[var(--radius-control)] bg-[var(--color-danger-soft)] p-3 text-[var(--color-danger)]">
                {syncResult.result.error}
              </p>
            ) : (
              <dl className="grid grid-cols-2 gap-3">
                {(['fetched', 'created', 'duplicates', 'skipped', 'rejected', 'failed'] as const).map((key) => (
                  <div key={key}>
                    <dt className="t-caption">{t(`integrations.sync_${key}`)}</dt>
                    <dd className="tabular text-[1.0625rem] font-semibold" dir="ltr">
                      {formatNumber(syncResult.result[key], i18n.language)}
                    </dd>
                  </div>
                ))}
              </dl>
            )}

            {(failures.data?.failures.length ?? 0) > 0 && (
              <ul className="space-y-1.5" data-testid="pull-failures">
                {failures.data!.failures.map((row) => (
                  <li
                    key={row.row_key}
                    className="t-small flex items-center justify-between gap-3 rounded-[var(--radius-control)] bg-[var(--color-danger-soft)] px-3 py-2"
                  >
                    <span className="truncate" dir="ltr">{row.row_key}</span>
                    <span className="tabular shrink-0 text-[var(--color-danger)]" dir="ltr">
                      {row.error.split('\\').pop()} ×{row.attempts}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}
      </Modal>

      <Modal
        open={Boolean(secret)}
        onClose={() => setSecret(null)}
        title={t('integrations.webhookUrl')}
        description={t('integrations.secretOnce')}
        footer={<Button onClick={() => setSecret(null)}>{t('common.close')}</Button>}
      >
        <div className="space-y-4">
          <Field label={t('integrations.webhookUrl')} value={secret?.url ?? ''} />
          <Field label={t('integrations.webhookSecret')} value={secret?.secret ?? ''} />
          <pre
            dir="ltr"
            className="overflow-x-auto rounded-[var(--radius-control)] bg-[var(--color-ink)] p-3 text-[0.8125rem] leading-relaxed text-[var(--color-ink-inverted)]"
          >
{`curl -X POST '${secret?.url ?? ''}' \\
  -H 'Content-Type: application/json' \\
  -H 'X-Webhook-Secret: ${secret?.secret ?? ''}' \\
  -d '{"name":"Ahmed","mobile":"0512345678","city":"Riyadh"}'`}
          </pre>
        </div>
      </Modal>

      <ImportModal open={importOpen} onClose={() => setImportOpen(false)} projectFromLink={projectFromLink()} />
    </>
  )
}

/**
 * Whether leads are still arriving, and how many of them are the same lead.
 *
 * The headline is the count and the duplicate share side by side. A rate on
 * its own is unreadable — 50% of two events is not the same problem as 50% of
 * four hundred — so the total is stated beside it rather than under a hover.
 */
function IngestionCard() {
  const { t, i18n } = useTranslation()

  const { data, isLoading } = useQuery({
    queryKey: ['ingestion', 30],
    queryFn: () => fetchIngestion(30),
  })

  const summary = data?.summary
  const empty = !isLoading && (summary?.total ?? 0) === 0

  return (
    <ChartCard
      title={t('charts.ingestion.title')}
      description={t('charts.ingestion.hint')}
      height={200}
      loading={isLoading}
      empty={empty}
      emptyMessage={t('charts.ingestion.empty')}
      testId="ingestion-card"
      table={
        data && {
          head: [t('charts.journey.when'), t('charts.ingestion.accepted'), t('charts.ingestion.duplicates')],
          rows: data.daily.map((day) => [day.date, day.accepted, day.duplicates]),
        }
      }
      footer={
        summary && summary.total > 0 ? (
          <div className="flex flex-wrap items-baseline gap-x-6 gap-y-1">
            <span className="t-caption">
              {t('charts.ingestion.total')}{' '}
              <span className="tabular t-body font-medium" dir="ltr">
                {formatNumber(summary.total, i18n.language)}
              </span>
            </span>
            <span className="t-caption">
              {t('charts.ingestion.duplicateRate')}{' '}
              <span className="tabular t-body font-medium" dir="ltr">
                {summary.duplicate_rate === null
                  ? t('charts.ingestion.noRate')
                  : `${summary.duplicate_rate}%`}
              </span>
            </span>
          </div>
        ) : undefined
      }
    >
      <div className="space-y-2">
        <IngestionChart days={data?.daily ?? []} />
        {data && data.by_provider.length > 0 && (
          <div className="border-t border-[var(--color-line)] pt-3">
            <p className="t-card-title flex items-center gap-1 px-5 pb-2">{t('charts.ingestion.sources')}<Hint text={t('charts.ingestion.sourcesHint')} /></p>
            <IngestionSources sources={data.by_provider} />
          </div>
        )}
      </div>
    </ChartCard>
  )
}

/**
 * Where an access token is actually entered.
 *
 * The page named the credentials each source needs and offered no way to
 * supply them, so every pull-based provider — TikTok, Snapchat, LinkedIn,
 * Google Sheets — could be "connected" and could never deliver a lead. The
 * only route in was an API call the customer was never told about.
 *
 * Values are write-only. The server returns which keys are set and never what
 * they are, so a saved secret shows as saved and an empty field means "leave
 * it alone" rather than "clear it".
 */
function CredentialsModal({
  card,
  onClose,
  onSaved,
}: {
  card: IntegrationCard | null
  onClose: () => void
  onSaved: () => void
}) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [values, setValues] = useState<Record<string, string>>({})

  const save = useMutation({
    mutationFn: async () => {
      const filled = Object.fromEntries(
        Object.entries(values).filter(([, value]) => value.trim() !== ''),
      )

      // A provider with no integration row yet has to be created before it can
      // be given anything to hold.
      const id =
        card?.integration?.id ??
        (await apiPost<{ integration: { id: string } }>('/integrations', { provider: card?.provider }))
          .integration.id

      return apiPatch(`/integrations/${id}`, { credentials: filled })
    },
    onSuccess: () => {
      setValues({})
      toast(t('integrations.credentialsSaved'), 'success')
      onSaved()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    /*
      A source's settings are a drawer, not a dialog: the grid of sources stays
      visible beside it, which is how somebody checks one source's keys against
      the state of the rest without losing their place.
    */
    <Drawer
      open={Boolean(card)}
      onClose={onClose}
      testId="credentials-drawer"
      title={t('integrations.credentialsTitle')}
      description={t('integrations.credentialsHint')}
      footer={
        <>
          <Button variant="outline" onClick={onClose}>{t('common.cancel')}</Button>
          <Button loading={save.isPending} onClick={() => save.mutate()} data-testid="save-credentials">
            {t('common.save')}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {card?.required_credentials.map((key) => {
          const stored = card.integration?.configured_credentials.includes(key)

          return (
            <label key={key} className="block">
              <span className="t-small mb-1 block font-medium" dir="ltr">{key}</span>
              <input
                type="password"
                autoComplete="off"
                dir="ltr"
                data-testid={`credential-${key}`}
                placeholder={stored ? t('integrations.credentialStored') : ''}
                value={values[key] ?? ''}
                onChange={(event) => setValues((previous) => ({ ...previous, [key]: event.target.value }))}
                className="field"
              />
            </label>
          )
        })}
      </div>
    </Drawer>
  )
}

function Field({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <p className="mb-1.5 text-[0.9375rem] font-medium">{label}</p>
      <div className="flex items-center gap-2">
        <code
          dir="ltr"
          className="min-w-0 flex-1 truncate rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2 text-[0.875rem]"
        >
          {value}
        </code>
        <CopyButton value={value} />
      </div>
    </div>
  )
}

/** Upload -> preview -> map -> import, in one dialog. */
/** The project a person came from, when they opened this page from its sources. */
function projectFromLink() {
  return new URLSearchParams(window.location.search).get('project')
}

function ImportModal({ open, onClose, projectFromLink: fromLink }: { open: boolean; onClose: () => void; projectFromLink: string | null }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const fileRef = useRef<HTMLInputElement>(null)

  const [step, setStep] = useState<'upload' | 'map' | 'done'>('upload')
  const [project, setProject] = useState(fromLink ?? '')
  const { data: projects } = useQuery({ ...projectListQuery, enabled: open })
  const [importId, setImportId] = useState('')
  const [headers, setHeaders] = useState<string[]>([])
  const [targets, setTargets] = useState<string[]>([])
  const [mapping, setMapping] = useState<Record<string, string>>({})
  const [result, setResult] = useState<{ imported: number; duplicates: number; failed: number } | null>(null)

  const upload = useMutation({
    mutationFn: async (file: File) => {
      const body = new FormData()
      body.append('file', file)

      const response = await http.post('/imports', body, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })

      return response.data.data as {
        import: { id: string }
        headers: string[]
        suggested_mapping: Record<string, string>
        target_fields: string[]
      }
    },
    onSuccess: (data) => {
      setImportId(data.import.id)
      setHeaders(data.headers)
      setMapping(data.suggested_mapping)
      setTargets(data.target_fields)
      setStep('map')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const process = useMutation({
    mutationFn: () => apiPost(`/imports/${importId}/process`, { mapping, ...(project ? { project_id: project } : {}) }),
    onSuccess: async () => {
      const detail = await apiGet<{
        import: { imported_rows: number; duplicate_rows: number; failed_rows: number }
      }>(`/imports/${importId}`)

      setResult({
        imported: detail.import.imported_rows,
        duplicates: detail.import.duplicate_rows,
        failed: detail.import.failed_rows,
      })
      setStep('done')

      void queryClient.invalidateQueries({ queryKey: ['leads'] })
      void queryClient.invalidateQueries({ queryKey: ['dashboard'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  function reset() {
    setStep('upload')
    setImportId('')
    setHeaders([])
    setMapping({})
    setResult(null)
    onClose()
  }

  return (
    <Modal
      open={open}
      onClose={reset}
      title={t('imports.title')}
      size="lg"
      footer={
        step === 'map' ? (
          <>
            <Button variant="ghost" onClick={reset}>{t('common.cancel')}</Button>
            <Button
              loading={process.isPending}
              disabled={Object.keys(mapping).length === 0}
              onClick={() => process.mutate()}
            >
              {t('imports.startImport')}
            </Button>
          </>
        ) : (
          <Button onClick={reset}>{t('common.close')}</Button>
        )
      }
    >
      {step === 'upload' && (
        <div className="py-6 text-center">
          <input
            ref={fileRef}
            type="file"
            accept=".csv,text/csv"
            className="sr-only"
            onChange={(e) => {
              const file = e.target.files?.[0]
              if (file) upload.mutate(file)
            }}
          />
          <Button
            size="lg"
            loading={upload.isPending}
            icon={<Upload className="size-4" />}
            onClick={() => fileRef.current?.click()}
          >
            {t('imports.upload')}
          </Button>
          <Hint className="mt-3" text={t('imports.uploadHint')} />
        </div>
      )}

      {step === 'map' && (
        <div className="space-y-3">
          <Hint text={t('imports.mappingHint')} />

          <FilterChips
            label={t('imports.project')}
            allLabel={t('imports.noProject')}
            testId="import-project"
            value={project}
            onChange={setProject}
            options={(projects ?? []).map((row) => ({ key: String(row.id), label: row.name }))}
          />

          {headers.map((header) => (
            <div key={header} className="flex items-center gap-3">
              <code className="min-w-0 flex-1 truncate rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2 text-[0.9375rem]">
                {header}
              </code>
              <ChoiceSelect
                value={mapping[header] ?? ''}
                onChange={(e) => {
                  const next = { ...mapping }
                  if (e.target.value) next[header] = e.target.value
                  else delete next[header]
                  setMapping(next)
                }}
                className="w-48 shrink-0"
                aria-label={header}
              >
                <option value="">{t('imports.ignore')}</option>
                {targets.map((field) => (
                  <option key={field} value={field}>
                    {t(`leads.${field}`, { defaultValue: field })}
                  </option>
                ))}
              </ChoiceSelect>
            </div>
          ))}
        </div>
      )}

      {step === 'done' && result && (
        <div className="py-6 text-center">
          <div className="mx-auto mb-4 grid size-12 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-status-won)_12%,transparent)] text-[var(--color-status-won)]">
            <Check className="size-6" aria-hidden />
          </div>
          <h3 className="text-[1.0625rem] font-semibold">{t('imports.done')}</h3>
          <div className="mt-4 flex justify-center gap-6 text-[0.9375rem]">
            <div>
              <p className="tabular text-xl font-semibold text-[var(--color-status-won)]">{result.imported}</p>
              <p className="text-[var(--color-ink-muted)]">{t('imports.imported')}</p>
            </div>
            <div>
              <p className="tabular text-xl font-semibold text-[var(--color-status-new)]">{result.duplicates}</p>
              <p className="text-[var(--color-ink-muted)]">{t('imports.duplicates')}</p>
            </div>
            <div>
              <p className="tabular text-xl font-semibold text-[var(--color-status-lost)]">{result.failed}</p>
              <p className="text-[var(--color-ink-muted)]">{t('imports.failed')}</p>
            </div>
          </div>
        </div>
      )}
    </Modal>
  )
}
