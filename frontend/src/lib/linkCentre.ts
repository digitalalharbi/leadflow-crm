import type { CampaignBoardRow, LinkCentreData, TrackingLink } from '@/features/tracking'
import type { Tone } from '@/components/visual/tones'

export type LinkState = 'paused' | 'expired' | 'quiet' | 'leaky' | 'earning' | 'running'

/** Taps with nobody turning into a lead before the link is called leaky: a lucky handful is not a finding. */
export const LEAKY_FROM = 20

/**
 * What a link is doing, from its own counts and nothing else. `quiet` is a live link nobody tapped in the period; `leaky` is one
 * that was tapped plenty and brought no lead; `earning` brought at least one. A paused or expired link is its own state.
 */
export function linkState(link: Pick<TrackingLink, 'is_active' | 'is_live' | 'stats'>): LinkState {
  if (!link.is_active) return 'paused'
  if (!link.is_live) return 'expired'
  const { clicks, leads } = link.stats
  if (leads > 0) return 'earning'
  if (clicks === 0) return 'quiet'
  if (clicks >= LEAKY_FROM) return 'leaky'

  return 'running'
}

export const STATE_TONE: Record<LinkState, Tone> = { paused: 'neutral', expired: 'warn', quiet: 'warn', leaky: 'bad', earning: 'good', running: 'brand' }

/** A state that wants somebody to do something. */
export const needsAction = (s: LinkState) => s === 'expired' || s === 'quiet' || s === 'leaky'

/** Leads over taps, from their own base; absent when nobody tapped. */
export const leadRate = (clicks: number | null | undefined, leads: number | null | undefined): number | null =>
  typeof clicks === 'number' && typeof leads === 'number' && clicks > 0 ? (leads / clicks) * 100 : null

/**
 * The funnel stages worth drawing: the page steps (view, form start, submit) exist only for links that open a page of ours.
 * A workspace with none of them is not "losing everybody at the page"; those steps are left out rather than drawn as zero.
 */
export function funnelStages(funnel: LinkCentreData['funnel']): LinkCentreData['funnel'] {
  const page = new Set(['view', 'form_start', 'submit'])
  const hasPage = funnel.some((r) => page.has(r.key) && r.count > 0)

  return funnel.filter((r) => hasPage || !page.has(r.key))
}

/** Share of the period's leads no link claimed; null when there were no leads at all. */
export const unknownShare = (u: LinkCentreData['unknown']): number | null => {
  const total = u.leads + u.claimed

  return total > 0 ? (u.leads / total) * 100 : null
}

/** The workspace's own tap-to-lead rate over the links given, from their sums (never an average of rates); null without taps. */
export function overallRate(links: Pick<TrackingLink, 'stats'>[]): number | null {
  const clicks = links.reduce((n, l) => n + l.stats.clicks, 0)

  return leadRate(clicks, links.reduce((n, l) => n + l.stats.leads, 0))
}
