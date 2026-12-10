/**
 * The date presets every screen offers, resolved to the `from` / `to` pair the API takes.
 *
 * Dates are plain calendar days (YYYY-MM-DD) in the browser's local day, which for the people using this is Riyadh.
 * The Saudi week starts on Sunday.
 */
export const DATE_PRESETS = ['today', 'yesterday', 'week', 'month', 'lastMonth', 'year'] as const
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
