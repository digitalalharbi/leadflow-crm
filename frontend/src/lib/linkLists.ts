/**
 * The list behind a number of the links analytics. The same filters the server counts with (the link, the period, and the
 * funnel's own step), so a number and the list it opens cannot disagree. Steps that are not about a lead (a tap, a view, a
 * form start, a submission) have no list, and `null` says so: no link is drawn to a page that would show something else.
 */
export interface ListScope {
  /** One link, by its public id. */
  linkId?: string
  /** All the links of a channel (the centre narrowed by a channel chip). */
  channel?: string
  /** Leads no link claimed. */
  unclaimed?: boolean
  range: { from: string; to: string }
}

/** Funnel steps that are a lead reaching a stage; the lead count itself has no step. */
const LEAD_STEPS: Record<string, string | undefined> = { leads: undefined, qualified: 'qualified', interested: 'interested', appointments: 'booked', visit: 'visit', visits: 'visit', reservation: 'reservation', reservations: 'reservation', won: 'won' }

export function leadsHref(scope: ListScope, key: string): string | null {
  if (!(key in LEAD_STEPS)) return null
  const q = new URLSearchParams({ date_from: scope.range.from, date_to: scope.range.to })

  if (scope.unclaimed) q.set('touched', '0')
  else if (scope.linkId) q.set('tracking_link', scope.linkId)
  else if (scope.channel) q.set('touch_channel', scope.channel)
  else q.set('touched', '1')

  const step = LEAD_STEPS[key]
  if (step) q.set('funnel', step)

  return `/leads?${q.toString()}`
}
