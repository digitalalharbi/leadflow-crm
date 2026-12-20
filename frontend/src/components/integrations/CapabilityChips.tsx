import { Download, History, MessageSquare, RotateCcw, ShieldCheck, RefreshCcw, Target, Webhook, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CAPABILITIES, type Capability, type CapabilityRow, type CapabilityStatus } from '@/features/integrationCapabilities'
import { cn } from '@/lib/cn'

const ICON: Record<Capability, LucideIcon> = {
  oauth: ShieldCheck, lead_pull: Download, webhook: Webhook, periodic_sync: RefreshCcw,
  history_import: History, conversions: Target, messaging: MessageSquare, reconnect: RotateCcw,
}

const TONE: Record<CapabilityStatus, string> = {
  VERIFIED: 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]',
  IMPLEMENTED_NOT_VERIFIED: 'bg-[var(--brand-soft)] text-[var(--brand)]',
  AWAITING_CREDENTIALS: 'bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] text-[var(--color-warning)]',
  BLOCKED_EXTERNAL: 'bg-[color-mix(in_srgb,var(--color-danger)_14%,transparent)] text-[var(--color-danger)]',
}

/**
 * One small icon per thing a platform can do, coloured by how far it has been proven. No sentence: the name and the
 * status sit in the tooltip, and what a platform does not offer is shown faint with its reason there.
 */
export function CapabilityChips({ row, only, className }: { row: CapabilityRow | undefined; only?: Capability[]; className?: string }) {
  const { t } = useTranslation()
  if (!row) return null

  const shown = (only ?? [...CAPABILITIES]).filter((c) => row[c] !== undefined)

  return (
    <div className={cn('flex flex-wrap gap-1', className)} data-testid="capability-chips">
      {shown.map((c) => {
        const cell = row[c]
        const Icon = ICON[c]
        const label = t(`capabilities.name.${c}`)
        const title = cell.status ? `${label} — ${t(`capabilities.status.${cell.status}`)}` : `${label} — ${t(`capabilities.reason.${cell.reason ?? 'not_built'}`)}`

        return (
          <span
            key={c}
            title={title}
            aria-label={title}
            data-capability={c}
            data-status={cell.status ?? 'none'}
            className={cn('grid size-6 place-items-center rounded-full', cell.status ? TONE[cell.status] : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-subtle)] opacity-50')}
          >
            <Icon className="size-3" aria-hidden />
          </span>
        )
      })}
    </div>
  )
}
