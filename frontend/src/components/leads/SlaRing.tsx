import { Timer } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { LeadListItem } from '@/types/api'
import { cn } from '@/lib/cn'

/** Minutes as the shortest reading a person scans: "٤٠ د" under two hours, "٣ س" after. */
export function slaTime(minutes: number, t: (key: string, o?: Record<string, unknown>) => string): string {
  return minutes < 120 ? t('leadsHub.sla.min', { n: Math.max(1, Math.round(minutes)) }) : t('leadsHub.sla.hour', { n: Math.round(minutes / 60) })
}

/**
 * The first-contact clock as a ring: it fills as the target nears and turns red once passed. Drawn only while the clock
 * runs (a lead nobody has reached); once somebody does, there is nothing to count and nothing is drawn. The sentence is
 * the tooltip, not text on the card.
 */
export function SlaRing({ sla, size = 36, className }: { sla: LeadListItem['sla']; size?: number; className?: string }) {
  const { t } = useTranslation()

  if (!sla) return null

  const stroke = 4
  const radius = (size - stroke) / 2
  const circumference = 2 * Math.PI * radius
  const filled = sla.target_minutes > 0 ? Math.min(1, sla.elapsed_minutes / sla.target_minutes) : 1
  const state = sla.breached ? 'late' : filled > 0.7 ? 'warn' : 'ok'
  const color = state === 'late' ? 'var(--color-danger)' : state === 'warn' ? 'var(--color-warning)' : 'var(--color-status-won)'
  const label = sla.breached
    ? t('leadsHub.sla.late', { time: slaTime(sla.elapsed_minutes - sla.target_minutes, t) })
    : t('leadsHub.sla.ok', { time: slaTime(sla.target_minutes - sla.elapsed_minutes, t) })

  return (
    <span
      role="img"
      aria-label={label}
      title={label}
      data-testid="sla-ring"
      data-state={state}
      className={cn('relative inline-grid shrink-0 place-items-center', className)}
      style={{ width: size, height: size, color }}
    >
      <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} className="-rotate-90" aria-hidden>
        <circle cx={size / 2} cy={size / 2} r={radius} fill="none" stroke="var(--color-surface-sunken)" strokeWidth={stroke} />
        <circle
          cx={size / 2} cy={size / 2} r={radius} fill="none" stroke="currentColor" strokeWidth={stroke} strokeLinecap="round"
          strokeDasharray={circumference} strokeDashoffset={circumference * (1 - filled)}
        />
      </svg>
      <Timer className="absolute size-3.5" aria-hidden />
    </span>
  )
}
