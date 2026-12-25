/**
 * The compact-design guard's verdict logic, kept free of the browser so it is unit-tested.
 *
 * A page that has not been rebuilt yet is only measured: its numbers go in the baseline (the allow-list) and may not get
 * worse. Every pull request that makes a page denser lowers its entry (`COMPACT_UPDATE=1` only ever lowers, never raises),
 * so the allow-list shrinks. A page that is registered as rebuilt answers to fixed budgets instead and has no allowance.
 */
export interface CompactMetrics {
  /** document height divided by the window height (1.0 is one screen) */
  screens: number
  /** visible card-like blocks taller than 200px that contain no other such block */
  bigBlocks: number
  /** cards drawn inside cards */
  nestedCards: number
  /** scroll containers other than the page itself that really scroll */
  scrollAreas: number
  /** share of sampled points of the main area that show bare background (no text, control or card edge) */
  wastedPct: number
  /** controls drawn outside the window, or not reachable at their own centre (covered, clipped) */
  unreachable: number
  /** elements whose content is cut by a fixed box (no ellipsis, no scroll) */
  clipped: number
  /** elements drawn beyond the window edge that nothing clips */
  outside: number
  /** milliseconds from navigation start until the network was idle */
  loadMs: number
}

export const LOWER_IS_BETTER: (keyof CompactMetrics)[] = ['screens', 'bigBlocks', 'nestedCards', 'scrollAreas', 'wastedPct', 'unreachable', 'clipped', 'outside', 'loadMs']

/** Budgets of a page registered as rebuilt. Zero tolerance for what is a defect (not a judgement), generous for what is. */
export const REBUILT_BUDGET: CompactMetrics = { screens: 1.6, bigBlocks: 4, nestedCards: 0, scrollAreas: 2, wastedPct: 35, unreachable: 0, clipped: 0, outside: 0, loadMs: 6000 }

/** Noise allowed before a number counts as worse: layout rounding and a slow runner must not make the guard flaky. */
const SLACK: Partial<Record<keyof CompactMetrics, number>> = { screens: 0.05, wastedPct: 2, loadMs: 2500 }

export type Baseline = Record<string, Partial<CompactMetrics>>

export interface Verdict { key: string; failures: string[]; improved: (keyof CompactMetrics)[] }

/** On a phone a page is a column, so its length budget is larger; every other budget is the same at every width. */
export const budgetFor = (width: number): CompactMetrics => ({ ...REBUILT_BUDGET, screens: width <= 768 ? 4 : REBUILT_BUDGET.screens })

export function judge(key: string, now: CompactMetrics, baseline: Baseline, rebuilt: boolean, width = 1440): Verdict {
  const budget = budgetFor(width)
  const failures: string[] = []
  const improved: (keyof CompactMetrics)[] = []
  const was = baseline[key]
  for (const m of LOWER_IS_BETTER) {
    const value = now[m]
    if (rebuilt) {
      if (value > budget[m]) failures.push(`${m} ${value} is over the budget ${budget[m]} of a rebuilt page`)
      continue
    }
    const allowed = was?.[m]
    if (allowed === undefined) continue // a page seen for the first time is measured, not failed
    if (value > allowed + (SLACK[m] ?? 0)) failures.push(`${m} went from ${allowed} to ${value}`)
    else if (value < allowed) improved.push(m)
  }
  return { key, failures, improved }
}

/** Lowers entries, never raises one, and adds first-seen keys. */
export function ratchet(baseline: Baseline, measured: Record<string, CompactMetrics>): Baseline {
  const next: Baseline = JSON.parse(JSON.stringify(baseline))
  for (const [key, now] of Object.entries(measured)) {
    const was = (next[key] ??= {})
    for (const m of LOWER_IS_BETTER) was[m] = was[m] === undefined ? now[m] : Math.min(was[m] as number, now[m])
  }
  return next
}
