/**
 * The arithmetic behind the three boards. Pure, so it is tested without a DOM.
 *
 * Absent data is never a zero and never a decline: a missing figure is `null`, and everything here
 * carries `null` through rather than turning it into a number somebody could misread.
 */

export const isNum = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v)

/**
 * The change from `previous` to `current`, in percent, from the raw values (never from rounded ones).
 * `null` when either side is absent, or when there was nothing before to measure against.
 * Both zero is a real "no change" (0), not an absence.
 */
export function pctChange(current: number | null | undefined, previous: number | null | undefined): number | null {
  if (!isNum(current) || !isNum(previous)) return null
  if (previous === 0) return current === 0 ? 0 : null

  return ((current - previous) / Math.abs(previous)) * 100
}

export type ChangeKind = 'good' | 'bad' | 'flat' | 'none'

/** Whether a change is good, bad, flat or unknown. `invert` is for costs and response times, where lower is better. */
export function changeKind(change: number | null, invert = false): ChangeKind {
  if (change === null) return 'none'
  // "Flat" is judged on what the pill shows: a change that rounds to 0% is not a movement.
  if (Math.round(change) === 0) return 'flat'

  return (change > 0) !== invert ? 'good' : 'bad'
}

/** `+12%`, `−4%`, `0%`, or `—` when there is no change to state. Rounded only here, at the last moment. */
export function formatChange(change: number | null): string {
  if (change === null) return '—'
  const rounded = Math.round(Math.abs(change))
  if (rounded === 0) return '0%'

  return `${change > 0 ? '+' : '−'}${rounded}%`
}

export interface FunnelStageInput { key: string; count: number | null | undefined }

/** Last stage over the first, in percent; `null` when the top of the funnel is empty or absent. */
export function overallRate(stages: FunnelStageInput[]): number | null {
  const first = stages[0]?.count
  const last = stages[stages.length - 1]?.count
  if (!isNum(first) || !isNum(last) || first <= 0) return null

  return (last / first) * 100
}

/** Each stage's share of the stage before it; the first has none. */
export function stepRates(stages: FunnelStageInput[]): (number | null)[] {
  return stages.map((s, i) => {
    if (i === 0) return null
    const prev = stages[i - 1].count
    if (!isNum(s.count) || !isNum(prev) || prev <= 0) return null

    return (s.count / prev) * 100
  })
}

/**
 * Where the funnel loses the most people: the step with the largest share lost, among steps that had
 * anyone to lose. `null` when no step lost anybody, so the board never invents a leak.
 */
export function biggestLeak(stages: FunnelStageInput[]): { index: number; lostPct: number; lost: number } | null {
  let best: { index: number; lostPct: number; lost: number } | null = null

  for (let i = 1; i < stages.length; i++) {
    const prev = stages[i - 1].count
    const now = stages[i].count
    if (!isNum(prev) || !isNum(now) || prev <= 0 || now >= prev) continue
    const lostPct = ((prev - now) / prev) * 100
    if (best === null || lostPct > best.lostPct) best = { index: i, lostPct, lost: prev - now }
  }

  return best
}

export interface RankRow { key: string; label: string; values: Record<string, number | null | undefined> }

/** Rows that match a search, sorted by a metric (absent values always last) or by name. */
export function rankRows<T extends RankRow>(rows: T[], opts: { metric: string; sort: 'value' | 'name'; dir: 'desc' | 'asc'; query?: string }): T[] {
  const q = (opts.query ?? '').trim().toLowerCase()
  const kept = q ? rows.filter((r) => r.label.toLowerCase().includes(q)) : rows.slice()
  const sign = opts.dir === 'desc' ? -1 : 1

  return kept.sort((a, b) => {
    if (opts.sort === 'name') return sign * a.label.localeCompare(b.label)
    const x = a.values[opts.metric]
    const y = b.values[opts.metric]
    if (!isNum(x) && !isNum(y)) return 0
    if (!isNum(x)) return 1
    if (!isNum(y)) return -1

    return sign * (x - y)
  })
}

/** A value's share of the positive total, in percent; `null` when it is absent or there is no total. */
export function shareOf(value: number | null | undefined, total: number): number | null {
  if (!isNum(value) || total <= 0) return null

  return (value / total) * 100
}

/** A part's share of a total as a whole percent; `null` when the part is absent or there is no total (never a made-up 0). */
export function percentOf(part: number | null | undefined, total: number | null | undefined): number | null {
  const s = shareOf(part, isNum(total) ? total : 0)

  return s === null ? null : Math.round(s)
}

/** The width (0-100) of a bar for `value` against `max`; a non-zero value never draws thinner than `floor`. Presentation only, never a KPI. */
export function barWidth(value: number | null | undefined, max: number, floor = 0): number {
  if (!isNum(value) || value <= 0 || max <= 0) return 0

  return Math.min(100, Math.max(floor, Math.round((value / max) * 100)))
}
