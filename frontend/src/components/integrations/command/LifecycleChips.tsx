import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, Plug, RefreshCcw, RotateCcw, Search, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { CapabilityStatus } from '@/features/integrationCapabilities'
import { apiGet } from '@/lib/api'
import { cn } from '@/lib/cn'

export const STAGES = ['connect', 'probe', 'sync', 'errors', 'retry'] as const
export type Stage = (typeof STAGES)[number]
export interface LifecycleSource { status: CapabilityStatus; stages: Record<Stage, { status: CapabilityStatus | null; reason?: string }> }

const ICON: Record<Stage, LucideIcon> = { connect: Plug, probe: Search, sync: RefreshCcw, errors: AlertTriangle, retry: RotateCcw }

const TONE: Record<CapabilityStatus, string> = {
  VERIFIED: 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]',
  IMPLEMENTED_NOT_VERIFIED: 'bg-[var(--brand-soft)] text-[var(--brand)]',
  AWAITING_CREDENTIALS: 'bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] text-[var(--color-warning)]',
  BLOCKED_EXTERNAL: 'bg-[color-mix(in_srgb,var(--color-danger)_14%,transparent)] text-[var(--color-danger)]',
}

/** Where the channel's own lifecycle stands, as the server reads it for this workspace; absent for a source it does not list. */
export function useSourceLifecycle(key: string) {
  return useQuery({
    queryKey: ['integration-hub', 'lifecycle'],
    queryFn: () => apiGet<{ sources: Record<string, LifecycleSource> }>('/integrations/hub/lifecycle').then((r) => r.sources),
    staleTime: 60_000,
    select: (all) => all[key] ?? null,
  })
}

/** Connect, test, sync, errors, retry: one icon each, coloured by how far it is proven; the words are tooltips. */
export function LifecycleChips({ source }: { source: LifecycleSource }) {
  const { t } = useTranslation()

  return (
    <div className="flex flex-wrap gap-1" data-testid="lifecycle-chips">
      {STAGES.map((stage) => {
        const cell = source.stages[stage]
        const Icon = ICON[stage]
        const label = t(`lifecycle.stage.${stage}`)
        const title = cell.status ? `${label} — ${t(`capabilities.status.${cell.status}`)}` : `${label} — ${t(`lifecycle.reason.${cell.reason ?? 'not_built'}`, { defaultValue: t('lifecycle.reason.not_built') })}`

        return (
          <span key={stage} title={title} aria-label={title} data-stage={stage} data-status={cell.status ?? 'none'}
            className={cn('grid size-6 place-items-center rounded-full', cell.status ? TONE[cell.status] : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-subtle)] opacity-50')}>
            <Icon className="size-3" aria-hidden />
          </span>
        )
      })}
    </div>
  )
}
