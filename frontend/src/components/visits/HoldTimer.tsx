import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { formatLastSeen } from '@/lib/format'
import { barWidth } from '@/components/boards/boardMath'

const HOUR = 3_600_000

/** What is left of a hold as a short word: "٣ س" style from the translation, days when over a day. */
export function holdLeft(expiresAt: string, now: number): { ms: number; days: number; hours: number } {
  const ms = new Date(expiresAt).getTime() - now

  return { ms, days: Math.floor(Math.max(0, ms) / (24 * HOUR)), hours: Math.floor(Math.max(0, ms) / HOUR) }
}

/**
 * The clock on a held unit: a bar that empties from the day it was held to the day it lapses, red under 24 hours.
 * Absent dates draw nothing rather than a full or empty bar.
 */
export function HoldTimer({ reservedAt, expiresAt, now = Date.now() }: { reservedAt: string | null; expiresAt: string | null; now?: number }) {
  const { t, i18n } = useTranslation()
  if (!expiresAt) return null

  const left = holdLeft(expiresAt, now)
  const start = reservedAt ? new Date(reservedAt).getTime() : null
  const span = start !== null ? new Date(expiresAt).getTime() - start : null
  const share = span && span > 0 ? barWidth(left.ms, span) : null
  const urgent = left.ms < 24 * HOUR

  return (
    <div className="mt-1.5" data-testid="hold-timer" data-urgent={urgent}>
      <div className="flex items-center justify-between gap-2 text-[0.8125rem]">
        <span className={cn('font-medium', urgent && 'text-[var(--color-danger)]')} data-testid="reservation-expiry" title={formatLastSeen(expiresAt, i18n.language)}>
          {left.ms <= 0 ? t('visits.holdLapsed') : left.days >= 1 ? t('visits.holdLeftDays', { count: left.days }) : t('visits.holdLeftHours', { count: Math.max(1, left.hours) })}
        </span>
        <span className="text-[var(--color-ink-subtle)]">{t('visits.holdUntil', { when: formatLastSeen(expiresAt, i18n.language) })}</span>
      </div>
      {share !== null && (
        <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={share}>
          <div className="h-full rounded-full" style={{ width: `${share}%`, background: urgent ? 'var(--color-danger)' : 'var(--brand)' }} />
        </div>
      )}
    </div>
  )
}
