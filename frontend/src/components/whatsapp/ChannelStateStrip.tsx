import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import type { WhatsappChannelState } from '@/types/api'

/** The five steps in order; `failed` is not a step but a state that overrides where the channel had got to. */
export const CHANNEL_STEPS = ['not_configured', 'awaiting_approval', 'connection_tested', 'ready_to_send', 'receive_tested'] as const

/**
 * Where the WhatsApp channel stands, as the server computed it from recorded facts. Steps up to the current one are
 * tinted, the current one is solid, and a failure replaces the whole strip's colour. The token is shown only as its
 * last four characters; the strip never has more than that to show.
 */
export function ChannelStateStrip({ state, last4, hasToken }: { state: WhatsappChannelState; last4?: string | null; hasToken: boolean }) {
  const { t } = useTranslation()
  const failed = state === 'failed'
  const at = CHANNEL_STEPS.indexOf(state as (typeof CHANNEL_STEPS)[number])

  return (
    <div className="min-w-0 space-y-2" data-testid="wa-channel-state" data-state={state} role="group" aria-label={t('whatsapp.channelState.label')}>
      <ol className="flex min-w-0 flex-wrap gap-1">
        {CHANNEL_STEPS.map((step, i) => {
          const current = !failed && i === at
          const reached = !failed && i < at
          return (
            <li
              key={step}
              data-testid={`wa-step-${step}`}
              aria-current={current ? 'step' : undefined}
              title={t(`whatsapp.channelState.${step}`)}
              className={cn(
                'min-w-0 max-w-full truncate rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium',
                current && 'bg-[var(--color-success)] text-white',
                reached && 'bg-[color-mix(in_srgb,var(--color-success)_16%,transparent)] text-[var(--color-success)]',
                !current && !reached && 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
              )}
            >
              {t(`whatsapp.channelState.${step}`)}
            </li>
          )
        })}
        {failed && (
          <li data-testid="wa-step-failed" aria-current="step" className="min-w-0 max-w-full truncate rounded-full bg-[var(--color-status-lost)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-white">
            {t('whatsapp.channelState.failed')}
          </li>
        )}
      </ol>
      <p className="t-caption font-mono text-[var(--color-ink-muted)]" dir="ltr" data-testid="wa-token-trace">
        {hasToken && last4 ? t('whatsapp.channelState.token', { last4 }) : t('whatsapp.channelState.noToken')}
      </p>
    </div>
  )
}
