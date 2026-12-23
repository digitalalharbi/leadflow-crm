import { previousRange } from '@/lib/dateRange'

/** The period before the one on screen, the same length; `null` when the period is open-ended (no before to compare with). */
export function beforeOf(dateFrom?: string, dateTo?: string) {
  return dateFrom && dateTo ? previousRange(dateFrom, dateTo) : null
}

/** The label a board gives a period. */
export const rangeLabel = (from?: string, to?: string) => (from && to ? `${from} → ${to}` : '—')

/** The sum of one figure over rows; a figure no row carries is absent, never zero. */
export function sumOf<T extends object>(rows: T[], key: keyof T & string): number | null {
  const values = rows.map((r) => (r as Record<string, unknown>)[key]).filter((v): v is number => typeof v === 'number' && Number.isFinite(v))

  return values.length === 0 ? null : values.reduce((a, b) => a + b, 0)
}
