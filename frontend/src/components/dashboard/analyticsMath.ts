import type { CampaignQualityRow } from '@/types/api'

export const isNum = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v)

export interface AnalyticsRow {
  key: string
  platform: string
  /** The campaign's name, or the platform's key when rows are grouped by platform. */
  name: string
  values: Record<string, number | null>
}

/** The platforms present in the rows, in first-seen order, so the chips never offer an empty choice. */
export function platformsOf(rows: CampaignQualityRow[]): string[] {
  return [...new Set(rows.filter((r) => r.leads > 0).map((r) => r.platform))]
}

/**
 * The rows the board ranks: every campaign with leads, or those campaigns summed per platform.
 * `platform` narrows first. Rates are recomputed from the sums when grouped (never averaged), and
 * a cost that nobody entered stays null — a campaign nobody costed is not free.
 */
export function analyticsRows(rows: CampaignQualityRow[], opts: { platform: string; by: 'campaign' | 'platform' }): AnalyticsRow[] {
  const pool = rows.filter((r) => r.leads > 0 && (opts.platform === '' || r.platform === opts.platform))

  if (opts.by === 'campaign') {
    return pool.map((r) => ({
      key: `${r.platform}:${r.campaign}`,
      platform: r.platform,
      name: r.campaign,
      values: {
        leads: r.leads, qualified: r.qualified, appointments: r.appointments, won: r.won,
        qualification_rate: r.qualification_rate, win_rate: r.win_rate, spend: r.spend, cpl: r.cost_per_lead,
      },
    }))
  }

  const sums = new Map<string, { leads: number; qualified: number; appointments: number; won: number; spend: number | null }>()
  for (const r of pool) {
    const s = sums.get(r.platform) ?? { leads: 0, qualified: 0, appointments: 0, won: 0, spend: null }
    s.leads += r.leads
    s.qualified += r.qualified
    s.appointments += r.appointments
    s.won += r.won
    if (r.spend !== null) s.spend = (s.spend ?? 0) + r.spend
    sums.set(r.platform, s)
  }

  return [...sums.entries()].map(([platform, s]) => ({
    key: platform,
    platform,
    name: platform,
    values: {
      leads: s.leads, qualified: s.qualified, appointments: s.appointments, won: s.won,
      qualification_rate: s.leads > 0 ? (s.qualified / s.leads) * 100 : null,
      win_rate: s.leads > 0 ? (s.won / s.leads) * 100 : null,
      spend: s.spend,
      cpl: s.spend !== null && s.leads > 0 ? s.spend / s.leads : null,
    },
  }))
}

/** The longest median among the steps that have one: the bar scale. Null when no step was measured. */
export function velocityScale(steps: { median_hours: number | null; count: number }[]): number | null {
  const measured = steps.filter((s) => isNum(s.median_hours) && s.count > 0).map((s) => s.median_hours as number)

  return measured.length > 0 ? Math.max(...measured) : null
}
