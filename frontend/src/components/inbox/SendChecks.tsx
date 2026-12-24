import { BellOff, Check, Copy, Link2Off, MailX, PhoneOff, ShieldBan, TimerOff, TriangleAlert, Zap } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import type { CheckKey, Preflight } from '@/features/sendSafety'

const ICON: Record<CheckKey, LucideIcon> = {
  connected: Link2Off, contact: PhoneOff, opt_out: ShieldBan, bounced: MailX, window: TimerOff, burst: Zap, quiet_hours: BellOff, duplicate: Copy, placeholders: TriangleAlert,
}

/**
 * What the server will say about this send, read ahead of the press: one chip per rule that is not clear, red where
 * it will be refused and amber where it goes but deserves a look. Everything clear reads as one green chip. Each
 * chip's longer wording is its tooltip.
 */
export function SendChecks({ result }: { result: Preflight | undefined }) {
  const { t } = useTranslation()
  if (!result) return null
  const open = result.checks.filter((check) => check.level !== 'ok')

  if (open.length === 0) {
    return (
      <span className="inline-flex items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-success)]" title={t('sendSafety.clear_tip')} data-testid="send-checks-clear">
        <Check className="size-3.5" aria-hidden />{t('sendSafety.clear')}
      </span>
    )
  }

  return (
    <div className="flex flex-wrap items-center gap-1.5" data-testid="send-checks">
      {open.map((check) => {
        const Icon = ICON[check.key]
        const extra = check.key === 'quiet_hours' && typeof check.detail === 'string'
          ? ` — ${new Date(check.detail).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}`
          : check.key === 'placeholders' && Array.isArray(check.detail) ? ` — ${check.detail.length}` : ''

        return (
          <span
            key={check.key}
            title={t(`sendSafety.${check.key}_tip`)}
            data-testid={`send-check-${check.key}`}
            data-level={check.level}
            className={cn(
              'inline-flex max-w-full items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold',
              check.level === 'block' ? 'bg-[color-mix(in_srgb,var(--color-danger)_13%,transparent)] text-[var(--color-danger)]' : 'bg-[var(--status-warn-bg)] text-[var(--status-warn-ink)]',
            )}
          >
            <Icon className="size-3.5 shrink-0" aria-hidden />
            <span className="min-w-0 truncate">{t(`sendSafety.${check.key}`)}{extra}</span>
          </span>
        )
      })}
    </div>
  )
}
