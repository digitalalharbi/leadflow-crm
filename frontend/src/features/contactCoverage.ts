import { apiGet } from '@/lib/api'

/** A share of a named whole. `value` is null (shown as a dash) with a `reason` when there is no whole. */
export interface CoverageShare {
  value: number | null
  numerator: number
  denominator: number
  sample: number
  reason: string | null
}

export interface CoverageOwnerRow {
  owner: { id: string; name: string } | null
  leads: number
  attempted: CoverageShare
  reached: CoverageShare
  without_attempt: number
  qualification_rate: CoverageShare
  visit_rate: CoverageShare
  close_rate: CoverageShare
}

export interface ContactCoverage {
  period: { from: string; to: string; timezone: string }
  scope: { kind: 'all' | 'own'; project: string | null; owner: string | null; first_contact_target_minutes: number; clock: string }
  eligible: number
  metrics: {
    attempt_coverage: CoverageShare
    successful_contact: CoverageShare
    reached_of_attempted: CoverageShare
    attempted_in_target: CoverageShare
    without_attempt: { count: number; denominator: number; sample: number }
    first_attempt_minutes: { median: number | null; p90: number | null; sample: number; reason: string | null }
    qualification_rate: CoverageShare
    visit_rate: CoverageShare
    close_rate: CoverageShare
    /** Communication quality: of the leads written to first, the share that answered inside `window_days`. */
    reply_rate: CoverageShare & { window_days: number }
    first_reply_minutes: { median: number | null; p90: number | null; sample: number; reason: string | null }
    unanswered: { count: number; denominator: number; sample: number }
    overdue: { count: number }
    follow_up_compliance: CoverageShare
  }
  by_owner: CoverageOwnerRow[]
  generated_at: string
}

export const fetchContactCoverage = (params: { from?: string; to?: string; project?: string; owner?: string }) =>
  apiGet<ContactCoverage>('/reports/contact-coverage', params)

/**
 * The Leads list behind a coverage number: the same rule the server counted with, over the same arrivals
 * (`date_from` / `date_to` are the arrival day). `owner` narrows to one person's leads.
 */
export function coverageLink(contact: 'attempted' | 'unattempted' | 'reached' | 'cohort_replied' | 'cohort_unanswered', period: { from?: string; to?: string }, owner?: string, project?: string): string {
  const q = new URLSearchParams({ contact })
  if (period.from) q.set('date_from', period.from.slice(0, 10))
  if (period.to) q.set('date_to', period.to.slice(0, 10))
  if (owner) q.set('assigned_to', owner)
  if (project) q.set('project_id', project)

  return `/leads?${q.toString()}`
}
