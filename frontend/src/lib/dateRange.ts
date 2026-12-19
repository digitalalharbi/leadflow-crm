/**
 * The date presets every screen offers, resolved to the `from` / `to` pair the API takes.
 *
 * Dates are plain calendar days (YYYY-MM-DD) in the browser's local day, which for the people using this is Riyadh.
 * The Saudi week starts on Sunday.
 */
export const DATE_PRESETS = ['today', 'yesterday', 'last7', 'last30', 'week', 'month', 'lastMonth', 'year'] as const
export type DatePreset = (typeof DATE_PRESETS)[number]
export type DateRangeKey = DatePreset | 'custom' | 'all'

export interface DateRange {
  from: string
  to: string
}

function iso(d: Date): string {
  const y = d.getFullYear()
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${y}-${m}-${day}`
}

export function presetRange(preset: DatePreset, now: Date = new Date()): DateRange {
  const day = new Date(now.getFullYear(), now.getMonth(), now.getDate())

  switch (preset) {
    case 'today':
      return { from: iso(day), to: iso(day) }
    case 'yesterday': {
      const y = new Date(day)
      y.setDate(y.getDate() - 1)
      return { from: iso(y), to: iso(y) }
    }
    case 'last7':
    case 'last30': {
      // Today and the days before it: "last 7 days" is 7 calendar days including today.
      const start = new Date(day)
      start.setDate(start.getDate() - (preset === 'last7' ? 6 : 29))
      return { from: iso(start), to: iso(day) }
    }
    case 'week': {
      const start = new Date(day)
      start.setDate(start.getDate() - start.getDay()) // Sunday
      return { from: iso(start), to: iso(day) }
    }
    case 'month':
      return { from: iso(new Date(day.getFullYear(), day.getMonth(), 1)), to: iso(day) }
    case 'lastMonth':
      return {
        from: iso(new Date(day.getFullYear(), day.getMonth() - 1, 1)),
        to: iso(new Date(day.getFullYear(), day.getMonth(), 0)),
      }
    case 'year':
      return { from: iso(new Date(day.getFullYear(), 0, 1)), to: iso(day) }
  }
}

/** Which preset a from/to pair is, if it is one; `custom` when it is any other pair, `all` when both are empty. */
export function rangeKey(from: string, to: string, now: Date = new Date()): DateRangeKey {
  if (!from && !to) return 'all'
  for (const preset of DATE_PRESETS) {
    const r = presetRange(preset, now)
    if (r.from === from && r.to === to) return preset
  }

  return 'custom'
}

/** Whole calendar days from `from` through today, for the screens that ask the API for "the last N days". */
export function daysSince(from: string, now: Date = new Date()): number {
  const [y, m, d] = from.split('-').map(Number)
  const start = new Date(y, m - 1, d)
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate())

  return Math.max(1, Math.round((today.getTime() - start.getTime()) / 86_400_000) + 1)
}

/**
 * The period every screen opens on. One definition, so the dashboard and the reports count the same leads
 * until somebody chooses otherwise; "all time" is a choice, never the silent default.
 */
export function defaultPeriod(now: Date = new Date()): DateRange {
  return presetRange('last30', now)
}

/** The period of the same length that ended the day before `from`; `null` for "all time", which has no before. */
export function previousRange(from: string, to: string): DateRange | null {
  if (!from || !to) return null
  const [fy, fm, fd] = from.split('-').map(Number)
  const [ty, tm, td] = to.split('-').map(Number)
  const start = new Date(fy, fm - 1, fd)
  const end = new Date(ty, tm - 1, td)
  const days = Math.round((end.getTime() - start.getTime()) / 86_400_000) + 1
  const prevEnd = new Date(start)
  prevEnd.setDate(prevEnd.getDate() - 1)
  const prevStart = new Date(prevEnd)
  prevStart.setDate(prevStart.getDate() - (days - 1))

  return { from: iso(prevStart), to: iso(prevEnd) }
}
