import type { Channel, OriginClass, OriginPlatform } from '@/features/tracking'

/** The tracking-link channel that belongs to a platform's lead source, or null when no link channel does. */
const CHANNEL_OF: Record<string, Channel> = { meta: 'meta', tiktok: 'tiktok', snapchat: 'snapchat', google_ads: 'google', x: 'x', linkedin: 'linkedin' }

export function channelOf(platform: string): Channel | null {
  return CHANNEL_OF[platform] ?? null
}

/** A count shown on a card: nothing yet is a dash, never a zero that reads as a measurement. */
export function countOrDash(value: number | null | undefined, hasData: boolean): number | null {
  return hasData && value !== null && value !== undefined ? value : null
}

/** The platforms that have a gap, worst first, each with the one action that closes it. */
export function gaps(platforms: OriginPlatform[]): OriginPlatform[] {
  return platforms.filter((p) => p.paid && p.missing > 0 && p.action !== null).toSorted((a, b) => b.missing - a.missing)
}

/** The segments of the origin bar: only classes that have leads, widths summing to 100. */
export function segments(classes: Record<OriginClass, number>): { key: OriginClass; count: number; width: number }[] {
  const order: OriginClass[] = ['tracked', 'campaign', 'organic', 'untraceable', 'paid_missing']
  const total = order.reduce((n, k) => n + (classes[k] ?? 0), 0)

  return total === 0 ? [] : order.filter((k) => (classes[k] ?? 0) > 0).map((key) => ({ key, count: classes[key], width: (classes[key] / total) * 100 }))
}

/** Platforms with leads this period and a link channel, for the one-click "make a link" buttons. */
export function linkablePlatforms(platforms: OriginPlatform[]): { platform: string; channel: Channel; leads: number }[] {
  return platforms.flatMap((p) => {
    const channel = channelOf(p.platform)

    return p.paid && p.leads > 0 && channel ? [{ platform: p.platform, channel, leads: p.leads }] : []
  }).toSorted((a, b) => b.leads - a.leads)
}
