import { useTranslation } from 'react-i18next'
import { Check, Minus, X } from 'lucide-react'
import { Badge, Card, CardBody } from '@/components/ui'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import type { ProviderStatus } from '@/features/platformApps'
import { cn } from '@/lib/cn'

export type CapabilityState = 'yes' | 'no' | 'conditional'

/** The shared WSLA provider as the platform console reads it: words and counts, never a token or a number. */
export interface WslaStatus {
  status: ProviderStatus
  review: 'submitted' | 'approved' | null
  base_url: string
  token_policy: 'admin' | 'locked'
  limits: { timeout_seconds: number; per_lead_per_minute: number; per_lead_per_minute_from_console: boolean }
  capabilities: Record<string, CapabilityState>
  workspaces: { total: number; connected: number; error: number; idle: number; workspaces: Array<{ name: string; state: 'connected' | 'error' | 'idle' }> }
}

const STATUS_TONE: Record<string, 'success' | 'info' | 'warning' | 'neutral'> = {
  READY_TO_CONNECT: 'success', AWAITING_PROVIDER_APPROVAL: 'info', AWAITING_CREDENTIALS: 'warning',
}
const CAP_ICON = { yes: Check, no: X, conditional: Minus } as const
const CAP_TONE: Record<CapabilityState, string> = {
  yes: 'text-[var(--color-success)]', no: 'text-[var(--color-ink-subtle)]', conditional: 'text-[var(--color-warning)]',
}

/** One board for the shared provider: where it stands, what it can do, its limits and who is connected through it. */
export function WslaStatusCard({ wsla }: { wsla: WslaStatus }) {
  const { t } = useTranslation()
  const ws = wsla.workspaces

  return (
    <Card data-testid="wsla-status" data-status={wsla.status}>
      <CardBody className="space-y-3">
        <div className="flex min-w-0 items-center gap-2">
          <ProviderMark provider="wsla" />
          <span className="min-w-0 flex-1 truncate font-semibold" dir="ltr" title={wsla.base_url}>{wsla.base_url}</span>
          <Badge tone={STATUS_TONE[wsla.status] ?? 'neutral'}>{t(`platformAdmin.apps.statusWord.${wsla.status}`)}</Badge>
        </div>

        <div className="flex flex-wrap gap-1.5" data-testid="wsla-capabilities" aria-label={t('platformAdmin.wsla.capabilities')}>
          {Object.entries(wsla.capabilities).map(([key, state]) => {
            const Icon = CAP_ICON[state]
            return (
              <span
                key={key}
                title={t(`platformAdmin.wsla.state.${state}`)}
                data-testid={`wsla-cap-${key}`}
                data-state={state}
                className="inline-flex min-w-0 max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem]"
              >
                <Icon className={cn('size-3.5 shrink-0', CAP_TONE[state])} aria-hidden />
                <span className="truncate">{t(`platformAdmin.wsla.caps.${key}`)}</span>
              </span>
            )
          })}
        </div>

        <div className="grid grid-cols-2 gap-2 sm:grid-cols-5" data-testid="wsla-limits">
          <Stat label={t('platformAdmin.wsla.timeout')} value={String(wsla.limits.timeout_seconds)} />
          <Stat label={t('platformAdmin.wsla.perLead')} value={String(wsla.limits.per_lead_per_minute)} hint={wsla.limits.per_lead_per_minute_from_console ? t('platformAdmin.wsla.fromConsole') : undefined} />
          <Stat label={t('platformAdmin.wsla.connected')} value={String(ws.connected)} testId="wsla-ws-connected" />
          <Stat label={t('platformAdmin.wsla.error')} value={String(ws.error)} testId="wsla-ws-error" />
          <Stat label={t('platformAdmin.wsla.idle')} value={String(ws.idle)} testId="wsla-ws-idle" />
        </div>
      </CardBody>
    </Card>
  )
}

function Stat({ label, value, hint, testId }: { label: string; value: string; hint?: string; testId?: string }) {
  return (
    <div className="min-w-0 rounded-[var(--radius-md)] border border-[var(--color-line)] px-3 py-2" data-testid={testId}>
      <p className="truncate text-[0.75rem] text-[var(--color-ink-muted)]" title={label}>{label}</p>
      <p className="text-[1.125rem] font-semibold tabular-nums" title={hint}>{value}</p>
    </div>
  )
}
