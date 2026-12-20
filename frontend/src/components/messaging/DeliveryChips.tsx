import { AlertTriangle, CheckCheck, Eye, Reply, Send } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { formatNumber } from '@/lib/format'

type Counts = { sent: number | null; delivered: number | null; read: number | null; replied: number | null; failed: number | null }

const CHIPS: Array<{ key: keyof Counts; icon: LucideIcon; tone: string }> = [
  { key: 'sent', icon: Send, tone: 'var(--color-info)' },
  { key: 'delivered', icon: CheckCheck, tone: 'var(--brand)' },
  { key: 'read', icon: Eye, tone: 'var(--color-success)' },
  { key: 'replied', icon: Reply, tone: 'var(--color-success)' },
  { key: 'failed', icon: AlertTriangle, tone: 'var(--color-danger)' },
]

/**
 * Sent · delivered · read · replied · failed as five small chips. A figure the provider never gives is a dash, so an
 * email's missing delivery receipt can never be mistaken for zero deliveries.
 */
export function DeliveryChips({ counts, className }: { counts: Counts; className?: string }) {
  const { t, i18n } = useTranslation()

  return (
    <span className={cn('flex flex-wrap items-center gap-1', className)} data-testid="delivery-chips">
      {CHIPS.map(({ key, icon: Icon, tone }) => {
        const value = counts[key]
        const unknown = value === null || value === undefined

        return (
          <span
            key={key}
            title={`${t(`messaging.metric.${key}`)}${unknown ? ` — ${t('messaging.noSignal')}` : ''}`}
            className={cn('inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-semibold tabular-nums', unknown || value === 0 ? 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-subtle)]' : '')}
            style={unknown || value === 0 ? undefined : { color: tone, background: `color-mix(in srgb, ${tone} 12%, transparent)` }}
            data-testid={`chip-${key}`}
          >
            <Icon className="size-3.5" aria-hidden />
            {unknown ? '—' : formatNumber(value, i18n.language)}
          </span>
        )
      })}
    </span>
  )
}
