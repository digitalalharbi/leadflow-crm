import { useState } from 'react'
import { Check, Copy, Hourglass, Link2, RefreshCw, Wrench } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, Button, Card, CardBody } from '@/components/ui'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { STATE_TONE } from '@/features/integrationState'
import type { HealthRow } from '@/components/integrations/IntegrationGrid'
import { formatLastSeen, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import type { IntegrationCard, SyncResult } from '@/types/api'

const STATUS_LABEL = {
  // Fallback only: the ladder state is used whenever the server has one.
  connected: 'integrations.connected',
  not_connected: 'integrations.notConnected',
  configuration_required: 'integrations.configurationRequired',
  error: 'integrations.error',
} as const

export type SourceFix = 'reconnect' | 'retry' | 'endpoint' | null

/** The one press that is most likely to mend this source, or null when nothing is wrong. */
export function fixFor(card: IntegrationCard, health?: HealthRow): SourceFix {
  const broken = Boolean(health?.needs_reconnect || card.integration?.last_error || card.status === 'error')
  if (!broken) return null
  if (card.provider === 'meta' || card.approval_only || card.required_credentials.length > 0) return 'reconnect'
  if (card.pulls_leads && card.integration) return 'retry'
  return 'endpoint'
}

export interface SourceCardActions {
  connect: (provider: string) => void
  connecting: (provider: string) => boolean
  authorizeMeta: () => void
  authorizing: boolean
  /** Opens the place a platform account is approved (the ad accounts tab): there is no key to type here. */
  openAccount: (provider: string) => void
  sync: (id: string) => void
  syncing: (id: string) => boolean
  importHistory: (id: string) => void
  importingHistory: (id: string) => boolean
  probe: (id: string) => void
  probing: (id: string) => boolean
  probeResult: { id: string; ok: boolean; error: string | null } | null
  rotate: (id: string, url: string) => void
  disable: (id: string) => void
}

/**
 * One source: what state it is in, when it last and next ran, how much it has
 * brought, why it is failing in the provider's own words, and the one button
 * that mends it. Everything else is a quieter button below.
 */
export function SourceCard({ card, health, actions }: { card: IntegrationCard; health?: HealthRow; actions: SourceCardActions }) {
  const { t, i18n } = useTranslation()
  const integration = card.integration
  const fix = fixFor(card, health)
  // Linked, but nothing has arrived or been read: that is not shown as working.
  const unproven = card.status === 'connected' && card.evidence === 'none'
  const nextSync = health?.next_sync_at && !health.needs_reconnect
    ? new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { hour: 'numeric', minute: '2-digit' }).format(new Date(health.next_sync_at))
    : null

  const runFix = () => {
    if (fix === 'reconnect') {
      if (card.provider === 'meta') actions.authorizeMeta()
      else actions.openAccount(card.provider)
    }
    else if (fix === 'retry' && integration) actions.sync(integration.id)
    else actions.connect(card.provider)
  }

  return (
    /*
      `min-w-0`, or the page scrolls sideways on a phone: a grid item's minimum
      size is its content, and one of these holds a webhook URL that does not wrap.
    */
    <Card className={cn('flex min-w-0 flex-col', fix && 'border-[var(--color-danger)]/40')} id={`source-card-${card.provider}`} data-testid={`source-card-${card.provider}`}>
      <CardBody className="flex-1">
        <div className="flex items-start justify-between gap-2">
          <div className="flex min-w-0 items-center gap-2.5">
            <ProviderMark provider={card.provider} />
            <div className="min-w-0">
              <h3 className="t-card-title truncate">
                {t(`platforms.${card.provider}`, { defaultValue: card.provider === 'generic_webhook' ? 'Webhook' : card.provider })}
              </h3>
              <p className="t-caption" data-testid={`card-state-${card.provider}`}>
                {health?.state ? t(`integrationState.${health.state}`) : unproven ? t('integrations.hub.nothingYet') : t(STATUS_LABEL[card.status])}
              </p>
            </div>
          </div>
          <span
            className={cn(
              'mt-1 size-2 shrink-0 rounded-full',
              fix ? 'bg-[var(--color-danger)]' : card.status === 'connected' && !unproven ? 'bg-[var(--color-success)]'
                : card.status === 'configuration_required' || unproven ? 'bg-[var(--color-warning)]' : 'bg-[var(--color-border-strong)]',
            )}
            aria-hidden
          />
        </div>

        {(health?.needs_reconnect || health?.state) && (
          <div className="mt-2 flex flex-wrap gap-1">
            {health?.state && <Badge tone={STATE_TONE[health.state]}>{t(`integrationState.${health.state}`)}</Badge>}
            {health?.needs_reconnect && <Badge tone="danger">{t('health.reconnect')}</Badge>}
          </div>
        )}

        {integration && (
          <dl className="mt-3 grid grid-cols-3 gap-x-3 gap-y-1">
            <div>
              <dt className="t-caption text-[0.8125rem]">{t('integrations.leadsReceived')}</dt>
              <dd className="tabular text-[1.0625rem] font-semibold" dir="ltr">{formatNumber(integration.leads_received, i18n.language)}</dd>
            </div>
            <div>
              <dt className="t-caption text-[0.8125rem]">{t('integrations.lastSync')}</dt>
              <dd className="t-small" data-testid={`last-sync-${card.provider}`}>
                {integration.last_synced_at ? formatLastSeen(integration.last_synced_at, i18n.language) : t('health.never')}
              </dd>
            </div>
            {card.pulls_leads && (
              <div>
                <dt className="t-caption text-[0.8125rem]">{t('integrations.hub.nextSync')}</dt>
                <dd className="t-small" data-testid={`next-sync-${card.provider}`}>{nextSync ?? t('integrations.hub.notScheduled')}</dd>
              </div>
            )}
          </dl>
        )}

        {/* The provider's own words, not ours: "access token expired" tells somebody what to go and fix. */}
        {integration?.last_error && (
          <p dir="auto" className="notice notice-danger mt-3 text-start text-[0.875rem]" data-testid={`integration-error-${card.provider}`}>
            {integration.last_error}
          </p>
        )}

        {/* What is still missing, as names (admin only): a small chip each, nothing to read. */}
        {card.missing && card.missing.length > 0 && (
          <ul className="mt-2 flex flex-wrap gap-1" data-testid={`missing-${card.provider}`}>
            {card.missing.map((name) => (
              <li key={name} className="rounded-full bg-[var(--color-surface-muted)] px-2 py-0.5 text-[0.75rem] text-[var(--color-ink-muted)]">
                {t(`integrations.hub.missingFor.${name}`, { defaultValue: name })}
              </li>
            ))}
          </ul>
        )}

        {/* The owner has not registered this platform's app yet: nothing to type, nothing to press. */}
        {card.app_state === 'missing' && (
          <p className="mt-2 inline-flex items-center gap-1 text-[0.875rem] text-[var(--color-ink-subtle)]" title={t('adConnections.awaitingKeysHint')} data-testid={`awaiting-keys-${card.provider}`}>
            <Hourglass className="size-3.5" aria-hidden />
            {t('adConnections.awaitingKeys')}
          </p>
        )}

        {integration?.webhook_endpoints?.filter((endpoint) => endpoint.is_active !== false).map((endpoint) => (
          <div key={endpoint.id} className="mt-3 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2.5">
            <p className="text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">{t('integrations.webhookUrl')}</p>
            <div className="mt-1 flex items-center gap-1.5">
              <code className="min-w-0 flex-1 truncate text-[0.8125rem]" dir="ltr">{endpoint.url}</code>
              <CopyButton value={endpoint.url} />
            </div>
            <p className="t-caption mt-1" dir="auto">
              {t('integrations.hub.endpointCount', { n: endpoint.received_count })}
              {endpoint.last_received_at && ` · ${formatLastSeen(endpoint.last_received_at, i18n.language)}`}
            </p>
            <div className="mt-1 flex flex-wrap gap-1">
              <Button size="sm" variant="ghost" onClick={() => actions.rotate(endpoint.id, endpoint.url)} data-testid={`endpoint-rotate-${endpoint.id}`}>{t('integrations.rotateSecret')}</Button>
              <Button size="sm" variant="ghost" onClick={() => actions.disable(endpoint.id)} data-testid={`endpoint-disable-${endpoint.id}`}>{t('integrations.disableEndpoint')}</Button>
            </div>
          </div>
        ))}
      </CardBody>

      <div className="border-t border-[var(--color-line)] p-3">
        <div className="space-y-2">
          {fix && (
            <Button
              size="sm"
              className="w-full"
              icon={<Wrench className="size-4" />}
              loading={fix === 'reconnect' ? actions.authorizing : fix === 'retry' && integration ? actions.syncing(integration.id) : fix === 'endpoint' ? actions.connecting(card.provider) : false}
              onClick={runFix}
              data-testid={`fix-${card.provider}`}
            >
              {t(`integrations.hub.fix.${fix}`)}
            </Button>
          )}

          {/* A pulled source has no webhook URL to hand out; a pushed one has nothing to poll. */}
          {!card.pulls_leads && (
            <Button
              variant="outline" size="sm" className="w-full"
              loading={actions.connecting(card.provider)}
              onClick={() => actions.connect(card.provider)}
            >
              {integration ? t('integrations.generateEndpoint') : t('integrations.connect')}
            </Button>
          )}

          {card.provider === 'meta' && (
            <Button variant="outline" size="sm" className="w-full" icon={<Link2 className="size-4" />} loading={actions.authorizing} onClick={actions.authorizeMeta} data-testid="meta-authorize">
              {t('integrations.connectMeta')}
            </Button>
          )}

          {(card.approval_only || card.required_credentials.length > 0) && card.provider !== 'meta' && card.app_state !== 'missing' && (
            <Button variant="outline" size="sm" className="w-full" icon={<Link2 className="size-4" />} onClick={() => actions.openAccount(card.provider)} data-testid={`account-${card.provider}`}>
              {t('integrations.connectAccount')}
            </Button>
          )}

          {card.pulls_leads && integration && (
            <Button variant="outline" size="sm" className="w-full" icon={<RefreshCw className="size-4" />} loading={actions.syncing(integration.id)} onClick={() => actions.sync(integration.id)} data-testid={`sync-${card.provider}`}>
              {t('integrations.syncNow')}
            </Button>
          )}

          {card.pulls_leads && integration && card.provider !== 'google_sheets' && (
            <Button variant="ghost" size="sm" className="w-full" loading={actions.importingHistory(integration.id)} onClick={() => actions.importHistory(integration.id)} title={t('integrations.historyHint')} data-testid={`history-${card.provider}`}>
              {t('integrations.importHistory')}
            </Button>
          )}

          {card.pulls_leads && integration && (
            <>
              <Button variant="ghost" size="sm" className="w-full" loading={actions.probing(integration.id)} onClick={() => actions.probe(integration.id)} data-testid={`test-${card.provider}`}>
                {t('integrations.testConnection')}
              </Button>
              {actions.probeResult && actions.probeResult.id === integration.id && (
                <p role="status" className={actions.probeResult.ok ? 'text-[0.8125rem] text-[var(--color-success)]' : 'text-[0.8125rem] text-[var(--color-danger)]'} data-testid={`test-result-${card.provider}`}>
                  {actions.probeResult.ok ? t('integrations.testOk') : actions.probeResult.error ?? t('integrations.testFailed')}
                </p>
              )}
            </>
          )}
        </div>
      </div>
    </Card>
  )
}

export type { SyncResult }

export function CopyButton({ value }: { value: string }) {
  const { t } = useTranslation()
  const [copied, setCopied] = useState(false)

  return (
    <button
      type="button"
      aria-label={copied ? t('common.copied') : t('common.copy')}
      onClick={() => {
        void navigator.clipboard.writeText(value)
        setCopied(true)
        setTimeout(() => setCopied(false), 1800)
      }}
      className={cn(
        'grid size-8 shrink-0 place-items-center rounded-[var(--radius-control)] border border-[var(--color-border)]',
        copied ? 'text-[var(--color-status-won)]' : 'text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-sunken)]',
      )}
    >
      {copied ? <Check className="size-4" aria-hidden /> : <Copy className="size-4" aria-hidden />}
    </button>
  )
}
