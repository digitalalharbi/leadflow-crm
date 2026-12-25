import { useQuery } from '@tanstack/react-query'
import { useNavigate } from 'react-router-dom'
import { Activity, Bot, Clock, Database, Mail, MessageCircle, Megaphone, Server, ShieldCheck, Workflow, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, ErrorState, MetricPill, SkeletonCards } from '@/components/ui'
import { StateRibbon } from '@/components/status'
import { useState } from 'react'
import { apiGet } from '@/lib/api'
import { fetchReadiness, type InfraItem, type ReadinessItem } from '@/features/readiness'
import { appState, serviceState } from '@/components/platform/PlatformApps'
import { CONN_SEVERITY, CONN_VISUAL_TONE, worstOf, type ConnState } from '@/features/connState'
import type { PlatformService, ProviderApp } from '@/features/platformApps'
import type { QueueBoardData } from '@/components/platform/QueueBoard'
import { formatDate, formatLastSeen, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

interface Service {
  key: string
  icon: LucideIcon
  state: ConnState
  /** One short line: what is true now. */
  what: string
  /** One short line: what is needed, or nothing. */
  need: string
  figure?: string
  /** Where the fix is: a console section. */
  to: string
  /** Proof level in the ladder's own word: a saved key is not a live check. */
  proof?: string
}

interface PlatformHealth {
  platform: string
  connections: number
  live: number
  sandbox: number
  failing: number
  error_rate: number | null
  error_classes: Record<string, number>
  last_sync_ok_at: string | null
  last_test_ok_at: string | null
  token_expires_at: string | null
  tokens_expiring: number | null
}

interface HealthData {
  platforms: PlatformHealth[]
  signatures?: { rejected_7d: number | null }
  sending?: { state: 'ok' | 'degraded' | 'failing' | null; sent_7d: number | null; failed_7d: number | null }
}

const INFRA_ICON: Record<string, LucideIcon> = { database: Database, redis: Server, queues: Workflow, horizon: Activity, backups: Database, logs: Activity, error_tracking: ShieldCheck }

/**
 * The owner's first screen: every service the platform depends on as one card in the card logic, worst first, with the
 * link to fix it. A saved key never makes a service "ready"; the card says how far the proof goes (the ladder's own
 * word), and test mode stays apart from live. Composed from the three reads the console already owns (the provider apps,
 * the readiness report, the queue health), so it adds no second truth.
 */
export function ServiceCentre() {
  const { t, i18n } = useTranslation()
  const navigate = useNavigate()
  const [filter, setFilter] = useState<ConnState | ''>('')

  const apps = useQuery({ queryKey: ['platform-oauth-apps'], queryFn: () => apiGet<{ providers: ProviderApp[]; services: PlatformService[] }>('/super-admin/oauth-apps') })
  const readiness = useQuery({ queryKey: ['platform-readiness'], queryFn: () => fetchReadiness(true) })
  const health = useQuery({ queryKey: ['platform-service-health'], queryFn: () => apiGet<HealthData>('/super-admin/service-health') })
  const queues = useQuery({ queryKey: ['platform-queue-health'], queryFn: () => apiGet<QueueBoardData>('/super-admin/queue-health') })

  if (apps.isLoading || readiness.isLoading) return <SkeletonCards count={4} />
  if (apps.isError || !apps.data) return <ErrorState onRetry={() => void apps.refetch()} />

  const providers = apps.data.providers
  const services = apps.data.services
  const adState = worstOf(providers.map(appState).filter((s) => s !== 'idle'))
  const connected = providers.reduce((sum, p) => sum + p.workspaces.connected, 0)
  const trouble = providers.reduce((sum, p) => sum + p.workspaces.reconnect + p.workspaces.error, 0)
  const lastError = providers.map((p) => p.workspaces.last_error).filter((e): e is NonNullable<typeof e> => Boolean(e)).toSorted((a, b) => (b.at ?? '').localeCompare(a.at ?? ''))[0]
  const missing = providers.filter((p) => appState(p) === 'awaiting_credentials').length
  const review = providers.filter((p) => appState(p) === 'awaiting_provider_approval').length
  const ai = services.find((s) => s.service === 'ai')
  const mail = services.find((s) => s.service === 'mail')
  const wa = readiness.data?.items.find((i: ReadinessItem) => i.key === 'whatsapp')

  const list: Service[] = [
    {
      key: 'ads', icon: Megaphone, state: adState, to: '/platform/apps', figure: `${providers.length - missing - review}/${providers.length}`,
      what: t('platformAdmin.svc.adsWhat', { connected, trouble }),
      need: missing + review > 0 ? t('platformAdmin.svc.adsNeed', { missing, review }) : trouble > 0 ? t('platformAdmin.svc.adsTrouble', { count: trouble }) : t('connState.nothingNeeded'),
    },
    ...(ai ? [{
      key: 'ai', icon: Bot, state: serviceState(ai), to: '/platform/usage', what: ai.usage ? t('platformAdmin.svc.aiWhat', { calls: formatNumber(ai.usage.calls, i18n.language), workspaces: ai.usage.workspaces }) : '—',
      need: ai.missing.length > 0 ? t('platformAdmin.svc.missingKeys', { count: ai.missing.length }) : t('connState.nothingNeeded'),
    }] : []),
    ...(mail ? [{
      key: 'mail', icon: Mail, state: serviceState(mail), to: '/platform/apps', what: t('platformAdmin.svc.mailWhat'),
      need: mail.missing.length > 0 ? t('platformAdmin.svc.missingKeys', { count: mail.missing.length }) : t('connState.nothingNeeded'),
    }] : []),
    ...(wa ? [{
      key: 'whatsapp', icon: MessageCircle, to: '/platform/apps', proof: t(`integrationState.${wa.state}`),
      state: wa.status === 'live_verified' ? 'connected' as ConnState : wa.blocker ? 'awaiting_credentials' as ConnState : 'awaiting_provider_approval' as ConnState,
      what: wa.last_commissioning ? formatLastSeen(wa.last_commissioning.at, i18n.language) : '—', need: wa.blocker ? t(`readiness.blocker.${wa.blocker}`, { defaultValue: wa.blocker }) : t('connState.nothingNeeded'),
    }] : []),
    ...(queues.data ? [{
      key: 'queues', icon: Workflow, to: '/platform/queues',
      state: queues.data.totals.failed_24h > 0 ? 'error' as ConnState : (queues.data.worker_heartbeat_age_seconds ?? 0) > 300 ? 'reconnect' as ConnState : 'connected' as ConnState,
      what: t('platformAdmin.svc.queuesWhat', { failed: formatNumber(queues.data.totals.failed_24h, i18n.language) }),
      need: queues.data.totals.failed_24h > 0 ? t('platformAdmin.svc.queuesNeed') : t('connState.nothingNeeded'),
      figure: queues.data.totals.failed_24h > 0 ? formatNumber(queues.data.totals.failed_24h, i18n.language) : undefined,
    }] : []),
    ...(readiness.data?.infrastructure ?? []).filter((i: InfraItem) => !['queues'].includes(i.key)).map((i: InfraItem): Service => ({
      key: `infra-${i.key}`, icon: INFRA_ICON[i.key] ?? Server, to: '/readiness', proof: t(`integrationState.${i.ladder}`),
      state: i.last_error ? 'error' : i.state === 'live_verified' ? 'connected' : i.state === 'ready' ? 'awaiting_provider_approval' : 'idle',
      what: i.last_error ?? formatLastSeen(i.last_check, i18n.language), need: i.required_action ? t(`readiness.infra.action.${i.required_action}`, { defaultValue: i.required_action }) : t('connState.nothingNeeded'),
    })),
  ].toSorted((a, b) => CONN_SEVERITY[a.state] - CONN_SEVERITY[b.state])

  const shown = list.filter((s) => !filter || s.state === filter)

  return (
    <div className="space-y-3" data-testid="service-centre">
      <div className="flex min-w-0 flex-wrap gap-1.5" data-testid="service-pills">
        <MetricPill label={t('platformAdmin.svc.ready')} value={list.filter((s) => s.state === 'connected').length} tone="good" icon={ShieldCheck} />
        <MetricPill label={t('platformAdmin.svc.blocked')} value={list.filter((s) => ['awaiting_credentials', 'awaiting_provider_approval'].includes(s.state)).length} tone="warn" />
        <MetricPill label={t('platformAdmin.svc.degraded')} value={list.filter((s) => ['error', 'reconnect'].includes(s.state)).length} tone="bad" />
        <MetricPill label={t('platformAdmin.svc.workspaces')} value={connected > 0 ? formatNumber(connected, i18n.language) : null} />
        <MetricPill label={t('platformAdmin.svc.lastFailure')} value={lastError ? `${lastError.workspace}` : null} tone={lastError ? 'bad' : 'neutral'} />
      </div>

      <StateRibbon states={list.map((s) => s.state)} value={filter} onChange={setFilter} testId="service-ribbon" />

      <BoardGrid testId="service-grid" min="17rem" fill>
        {shown.map((service) => (
          <BoardCard
            key={service.key}
            testId={`service-${service.key}`}
            title={t(`platformAdmin.svc.names.${service.key.replace('infra-', '')}`, { defaultValue: service.key })}
            icon={service.icon}
            tone={CONN_VISUAL_TONE[service.state]}
            figure={service.figure}
            what={service.what}
            decision={service.need}
            meta={service.proof}
            foot={
              <button type="button" onClick={() => navigate(service.to)} className={cn('pressable rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-bold')} data-testid={`service-open-${service.key}`}>
                {t('platformAdmin.svc.fix')}
              </button>
            }
          />
        ))}
      </BoardGrid>

      {health.data && (
        <section className="space-y-2" data-testid="service-health">
          <h3 className="label-caps">{t('platformAdmin.svc.health.title')}</h3>
          <div className="flex min-w-0 flex-wrap gap-2" data-testid="health-signals">
            <MetricPill label={t('platformAdmin.svc.health.rejected')} value={health.data!.signatures?.rejected_7d ?? null} tone={(health.data!.signatures?.rejected_7d ?? 0) > 0 ? 'warn' : 'neutral'} testId="health-rejected" />
            <MetricPill
              label={t('platformAdmin.svc.health.sending')}
              value={health.data!.sending?.state ? `${t(`platformAdmin.svc.health.sendingState.${health.data!.sending.state}`)} · ${t('platformAdmin.svc.health.sentFailed', { sent: health.data!.sending.sent_7d ?? 0, failed: health.data!.sending.failed_7d ?? 0 })}` : null}
              tone={health.data!.sending?.state === 'failing' ? 'bad' : health.data!.sending?.state === 'degraded' ? 'warn' : health.data!.sending?.state === 'ok' ? 'good' : 'neutral'}
              testId="health-sending"
            />
          </div>
          {health.data.platforms.length > 0 && <BoardGrid testId="service-health-grid" min="15rem">
            {health.data.platforms.map((p) => {
              const worst = (Object.entries(p.error_classes).toSorted((a, b) => b[1] - a[1])[0] ?? [null])[0]
              return (
                <BoardCard
                  key={p.platform}
                  testId={`health-${p.platform}`}
                  title={t(`platformAdmin.svc.health.platform.${p.platform}`, { defaultValue: p.platform })}
                  icon={Clock}
                  tone={p.failing > 0 ? (p.error_rate !== null && p.error_rate >= 0.5 ? 'bad' : 'warn') : 'good'}
                  figure={p.error_rate === null ? '—' : `${Math.round(p.error_rate * 100)}%`}
                  share={p.error_rate === null ? null : p.error_rate * 100}
                  what={<span className="flex flex-wrap gap-1">
                    <MetricPill label={t('platformAdmin.svc.health.live')} value={p.live} tone="good" />
                    <MetricPill label={t('platformAdmin.svc.health.sandbox')} value={p.sandbox} tone={p.sandbox > 0 ? 'warn' : 'neutral'} />
                    <MetricPill label={t('platformAdmin.svc.health.lastSync')} value={p.last_sync_ok_at ? formatLastSeen(p.last_sync_ok_at, i18n.language) : null} />
                    <MetricPill label={t('platformAdmin.svc.health.tokenExpiry')} value={p.token_expires_at ? formatDate(p.token_expires_at, i18n.language) : null} tone={(p.tokens_expiring ?? 0) > 0 ? 'bad' : 'neutral'} testId={`health-token-${p.platform}`} />
                  </span>}
                  decision={worst ? t(`platformAdmin.svc.health.class.${worst}`, { count: p.failing }) : t('connState.nothingNeeded')}
                  foot={p.failing > 0 ? <button type="button" onClick={() => navigate('/platform/apps')} className="pressable rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-bold" data-testid={`health-fix-${p.platform}`}>{t('platformAdmin.svc.fix')}</button> : undefined}
                />
              )
            })}
          </BoardGrid>}
        </section>
      )}
    </div>
  )
}
