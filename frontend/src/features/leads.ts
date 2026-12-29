import type { FollowUpPlan } from './followUpPlan'
import { can, useAuth } from '@/stores/auth'
import { apiDelete, apiGet, apiGetPaginated, apiPatch, apiPost, apiPut } from '@/lib/api'
import type {
  FollowUp, Lead, LeadActivity, LeadAppointment, LeadCall, LeadListItem, LeadNote, LeadStatus, NextAction,
  LeadTemperature, PaginationMeta, Project, ProjectMetrics, Ref,
} from '@/types/api'

export interface LeadFilters {
  search?: string
  status?: string[]
  temperature?: string[]
  interest_level?: string[]
  classification?: string[]
  platform?: string[]
  project_id?: string
  assigned_to?: string
  date_from?: string
  date_to?: string
  overdue?: boolean
  priority?: boolean
  wrong_fit?: boolean
  unassigned?: boolean
  /** One of the data-quality issue keys; see DataQualityController. */
  data_issue?: string
  awaiting_contact?: boolean
  /** The contact-coverage lists (LeadCounters): attempted, unattempted, reached and the cohort rules, with date_from/date_to. */
  contact?: string
  /** A missed first-contact deadline or an overdue follow-up (LateLeads on the server). */
  late?: boolean
  replied?: boolean
  /** Only leads still being worked (not won, lost, invalid or no response). */
  open?: boolean
  /** A named list; the server defines each once (LeadCounters): needs_human, hot, awaiting_contact, overdue, uncontacted and the rest. */
  view?: string
  campaign_name?: string
  /** Stalled leads (LeadCounters 'stalled'), the list behind the pipeline's stalled numbers. */
  stalled?: boolean
  /** Qualification status keys, the list behind a qualification number. */
  qualification_status?: string[]
  /** Lost-reason keys, the list behind a win/loss row. */
  lost_reason?: string[]
  /** The leads one tracking link claimed first (its public id), the list behind a link's number. */
  tracking_link?: string[]
  /** The list behind a source's number: leads with a registration from this channel, new (received) or returning (duplicates), in the last N days. */
  source_channel?: string
  source_kind?: 'received' | 'duplicates' | 'all'
  source_days?: number
  /** The leads linked to one synced campaign or ad (their uuids): the list behind a campaign's or an ad's number on the marketing screens. */
  /** The platform's own ids, as a lead carries them: the list behind one step of its ad chain. */
  campaign_id?: string
  adset_id?: string
  ad_id?: string
  campaign_ref?: string[]
  ad_ref?: string[]
  /** One branch of the ad hierarchy by the platform's own ids: source and the steps below it (an id, or `none` for no such step). The list behind a hierarchy number. */
  hier?: Record<string, string>
  /** Any link claimed them first ('1') or none did ('0'). */
  touched?: '0' | '1'
  touch_channel?: string
  /** Reached this funnel step or a later one: contacted, qualified, interested, opportunity (qualified and not lost), booked, visit, reservation, won. */
  funnel?: string
  /** The leads one automation rule matches right now: the list behind the rule card's count. */
  rule_match?: string
  /** The leads one form brought (its public id), and the step and state of what happened after it: the list behind a form-aftercare number. */
  landing_form?: string
  aftercare?: string
  /** Any of these tags, without case. */
  tag?: string
  /** What this workspace asks about its leads: field key → the chosen answers (a choice, yes/no) or a {from, to} range. */
  cf?: Record<string, string[] | string | { from?: string; to?: string }>
  follow_up?: string
  sort?: string
  direction?: 'asc' | 'desc'
  page?: number
  per_page?: number
}

/** The funnel steps a lead list can be opened on (`?funnel=`): each is a server condition (LeadFunnel), in the order a lead moves through them. */
export const FUNNEL_STEPS = ['contacted', 'qualified', 'interested', 'opportunity', 'booked', 'visit', 'reservation', 'won'] as const

export interface CustomFieldDef {
  key: string
  label: string
  type: 'text' | 'number' | 'select' | 'date' | 'boolean'
  options: string[]
}

/** The workspace's active custom fields — what the list's filters can ask about. */
export function fetchLeadCustomFields() {
  return apiGet<{ fields: CustomFieldDef[] }>('/leads/custom-fields')
}

export function fetchLeads(filters: LeadFilters) {
  return apiGetPaginated<LeadListItem[]>('/leads', filters as Record<string, unknown>) as Promise<{
    data: LeadListItem[]
    meta: PaginationMeta | undefined
  }>
}

/** One of the seven numbers: 0–100, and where it sits. */
export interface IntelMetric {
  value: number
  level: 'high' | 'medium' | 'low'
}

/**
 * How a lead is doing, in seven numbers. Computed on the server from facts the
 * product already holds; `reason` is the few words that explain it.
 */
export interface LeadIntelligence {
  health: IntelMetric
  intent: IntelMetric
  engagement: IntelMetric
  response: IntelMetric
  staleness: IntelMetric & { days: number }
  contactability: IntelMetric & { channels: { whatsapp: boolean; email: boolean; call: boolean } }
  completeness: IntelMetric & { missing: string[] }
  reason: string | null
  /** Interactions per day for the last two weeks, oldest first. Absent in lists. */
  trend: number[] | null
}

/** What the conversation said, as structured facts — and which engine read it. */
export interface ConversationFacts {
  /** `claude`, or `rules` when Claude was not available — `note` says why. */
  engine: 'claude' | 'rules' | null
  note: 'no_api_key' | 'claude_failed' | 'claude_empty' | null
  analyzed_at: string | null
  facts: {
    intent: { value: 'ready_to_buy' | 'interested' | 'inquiring' | 'comparing' | 'callback_request' | 'not_interested' | 'wrong_contact'; confidence: number } | null
    urgency: { value: 'high' | 'medium' | 'low'; timeline: string | null } | null
    service_interest: 'villa' | 'apartment' | 'townhouse' | 'land' | 'commercial' | null
    budget: { signal: 'stated' | 'tight' | 'flexible'; min?: number; max?: number; currency?: string } | null
    appointment_intent: 'requested' | 'interested' | null
    sentiment: 'positive' | 'neutral' | 'negative' | null
    objections: string[]
    /** Real estate facts the customer volunteered. */
    transaction?: 'buy' | 'rent' | 'invest' | null
    payment?: 'cash' | 'financing' | null
    purpose?: 'residence' | 'investment' | null
    reservation_intent?: 'ready' | 'interested' | null
    bedrooms?: number | null
    district?: string | null
  }
}

/** What is still unknown about what a lead wants — and the one thing to ask next. */
export interface QualificationGaps {
  known: string[]
  gaps: string[]
  next: string | null
  total: number
  percent: number
}

/** What a rep needs in the first ten seconds after automation hands them a lead. */
export interface HandoffBrief {
  reason: { code: string | null; words: string }
  since: string | null
  summary: {
    project: string | null; city: string | null; platform: string | null; campaign: string | null
    budget: { min?: number; max?: number } | null; timeline: string | null; property: string | null
    score: number; temperature: string | null; priority: boolean
  }
  why_now: { signals: string[]; said: string | null }
  qualification: { status: string | null; done: number; total: number; answered: { label: string; value: string }[]; missing: string[] }
  objections: string[]
  mood: { intent: string | null; urgency: string | null; sentiment: string | null }
  engine: 'claude' | 'rules' | null
  last_conversation: { who: 'customer' | 'rep' | 'automation'; channel: string; text: string; at: string | null }[]
  next_action: { action: string; urgency: string; reason: string } | null
  /** How interested they are, and how long they may still wait. */
  interest?: { level: string; sla: { state: 'ok' | 'due_soon' | 'breached' | 'done'; minutes_left: number } | null } | null
  /** Who spoke last, and when. */
  last_activity?: { who: 'customer' | 'rep' | 'automation'; at: string | null } | null
}

export function analyzeConversation(leadId: string) {
  return apiPost<{ conversation: ConversationFacts }>(`/leads/${leadId}/conversation/analyze`, {})
}

/** A person's contact attempts and the system's messages, kept apart, plus the customer's consent. */
export interface LeadContactSummary {
  first_attempt_at: string | null
  first_reached_at: string | null
  human_attempts: number
  automatic_messages: number
  last_attempt: { at: string; outcome: 'reached' | 'no_answer' | 'wrong_number' | 'busy' | 'callback' | 'declined' | 'pending'; by: string | null } | null
  last_inbound_at: string | null
  consent: { whatsapp: boolean; email: boolean }
}

export interface LeadDetailResponse {
  lead: Lead
  contact?: LeadContactSummary
  conversation?: ConversationFacts
  qualification_gaps?: QualificationGaps
  /** Present while a person holds a lead automation handed over. */
  handoff?: HandoffBrief | null
  /** The next week of automatic follow-up: null for a lead that predates the planner. */
  follow_up?: FollowUpPlan | null
  intelligence?: LeadIntelligence
  activities: LeadActivity[]
  notes: LeadNote[]
  follow_ups: FollowUp[]
  next_action: NextAction
  /** Where the reply clock stands for an interested lead (the same one the work queue shows); null for a lead with no clock. */
  sla?: { level: string; state: 'ok' | 'due_soon' | 'breached' | 'done'; target_minutes: number; since: string; deadline: string; minutes_left: number } | null
  /** What the customer did that makes now the moment: replied, opened the brochure… */
  signals?: string[]
  calls: LeadCall[]
  appointments: LeadAppointment[]
}

export function fetchLead(id: string) {
  return apiGet<LeadDetailResponse>(`/leads/${id}`)
}

export function createLead(payload: Record<string, unknown>) {
  /*
   * `restored` is not the same event as `duplicate`.
   *
   * One means the lead is already in the list; the other means a lead somebody
   * deleted has just come back, with the name and notes it had. Telling a
   * person "this number already exists" about a record they cannot see is the
   * confusing half of that.
   */
  return apiPost<{ lead: Lead; duplicate: boolean; restored: boolean }>('/leads', payload)
}

export function updateLead(id: string, payload: Record<string, unknown>) {
  return apiPatch<{ lead: Lead }>(`/leads/${id}`, payload)
}

export function deleteLead(id: string) {
  return apiDelete(`/leads/${id}`)
}

export function assignLead(id: string, assignedTo: string | null) {
  return apiPost<{ lead: Lead }>(`/leads/${id}/assign`, { assigned_to: assignedTo })
}

export function changeLeadStatus(
  id: string,
  status: LeadStatus,
  /**
   * `deal_value` is optional even on a win. A sale recorded without its value
   * is still a sale, and refusing to close one until somebody knows the final
   * figure is how a CRM ends up with a stage people route around.
   */
  extra?: { lost_reason_id?: string; lost_note?: string; deal_value?: number; decision_reason?: string },
) {
  return apiPost<{ lead: Lead }>(`/leads/${id}/status`, { status, ...extra })
}

export type BulkAction = 'assign' | 'status' | 'temperature' | 'tags' | 'delete'

export interface BulkResult {
  action: BulkAction
  requested: number
  done: number
  done_ids: string[]
  skipped: Array<{ id: string; reason: 'not_found' | 'forbidden' | 'invalid' | 'unchanged' }>
}

export interface BulkPayload {
  action: BulkAction
  assigned_to?: string | null
  status?: LeadStatus
  lost_reason_id?: string
  lost_note?: string
  temperature?: LeadTemperature
  add_tags?: string[]
  remove_tags?: string[]
  confirm?: boolean
}

/** The most leads one "every lead that matches" run covers; the server enforces the same ceiling. */
export const BULK_FILTER_MAX = 5000

/** One action on many leads: the server runs each through the single-lead rules and reports what it skipped. */
export function bulkLeads(payload: BulkPayload & { ids: string[] }) {
  return apiPost<BulkResult>('/leads/bulk', payload)
}

export interface BulkOperation {
  id: string
  action: BulkAction
  status: 'queued' | 'running' | 'done' | 'failed'
  total: number
  processed: number
  done: number
  skipped: Record<string, number>
  error: string | null
  finished_at: string | null
}

/** Every lead matching the filters, frozen at the press and worked through in the background. */
export function bulkLeadsByFilter(payload: BulkPayload & { filters: Record<string, unknown> }) {
  return apiPost<{ operation: BulkOperation }>('/leads/bulk', { ...payload, select: 'filter' })
}

export interface BulkPreview {
  requested: number
  would_change: number
  /** Why the rest would be left alone: unchanged, forbidden, not_found. */
  would_skip: Record<string, number>
}

/** What a bulk action would do, counted by the server's own rules; nothing is changed. */
export function previewBulk(payload: BulkPayload & ({ ids: string[] } | { filters: Record<string, unknown>; select: 'filter' })) {
  return apiPost<BulkPreview>('/leads/bulk', { ...payload, dry_run: true })
}

export function fetchBulkOperation(id: string) {
  return apiGet<{ operation: BulkOperation }>(`/leads/bulk/${id}`)
}

export function setLeadTags(id: string, tags: string[]) {
  return apiPut<{ lead: Lead }>(`/leads/${id}/tags`, { tags })
}

export function fetchLeadTags() {
  return apiGet<{ tags: Array<{ tag: string; count: number }> }>('/leads/tags')
}

export function changeLeadTemperature(id: string, temperature: LeadTemperature) {
  return apiPost<{ lead: Lead }>(`/leads/${id}/temperature`, { temperature })
}

export function addLeadNote(id: string, body: string) {
  return apiPost<{ note: LeadNote }>(`/leads/${id}/notes`, { body })
}

/**
 * `bridge` means the workspace's telephony is ringing the rep's own phone;
 * `manual` means the rep dials. A fallback reason is present when the first was
 * wanted and could not happen, so the screen can say why instead of the button
 * appearing to do nothing.
 */
export interface PlacedCall {
  id: string
  status: string
  mode: 'bridge' | 'manual'
  fallback_reason: string | null
}

export function logContact(id: string, channel: 'call' | 'whatsapp' | 'email' | 'no_answer') {
  return apiPost<{ lead: Lead; call: PlacedCall | null }>(`/leads/${id}/contact`, { channel })
}

/** A person's word on how interested a lead is; null hands the decision back to the numbers. */
export function setInterest(id: string, override: 'interested' | 'not_interested' | null) {
  return apiPost<{ lead: Lead }>(`/leads/${id}/interest`, { override })
}

/** Names only (`lite`): every picker used to pull the whole funnel board just to list its projects. */
/**
 * A picker that is only a convenience (the projects of a filter, the people to assign to) is not asked for by a role the
 * server would refuse it: it comes back empty, with no request. The two lists belong to other areas than the screen using them.
 */
export function fetchProjects() {
  if (!can.has(useAuth.getState().user, 'projects.view')) return Promise.resolve([] as Project[])

  return apiGet<{ projects: Project[] }>('/projects', { lite: 1 }).then((r) => r.projects)
}

/**
 * One cache entry for "the projects", whichever screen asks: five different keys used to mean five identical calls
 * on one page. Spread it into `useQuery({ ...projectListQuery, enabled })`.
 */
export const projectListQuery = { queryKey: ['projects', 'list'] as const, queryFn: fetchProjects, staleTime: 60_000 }

/** Projects with the funnel metrics their cards are built from. */
export function fetchProjectsWithMetrics() {
  return apiGet<{ projects: Project[]; metrics: ProjectMetrics[] }>('/projects')
}

export function fetchAssignableUsers() {
  if (!can.has(useAuth.getState().user, 'leads.view')) return Promise.resolve([] as (Ref & { role: string })[])

  return apiGet<{ users: (Ref & { role: string })[] }>('/users/assignable').then((r) => r.users)
}

export function fetchLostReasons() {
  return apiGet<{ lost_reasons: { id: string; label: string; is_active: boolean }[] }>(
    '/settings',
  ).then((r) => r.lost_reasons.filter((reason) => reason.is_active))
}

/** A set of filters somebody saved to have one press away. */
export interface SavedView {
  id: string
  name: string
  filters: Partial<LeadFilters>
}

export function fetchSavedViews() {
  return apiGet<{ views: SavedView[] }>('/leads/saved-views')
}

export function saveView(name: string, filters: Partial<LeadFilters>) {
  return apiPost<{ view: SavedView }>('/leads/saved-views', { name, filters })
}

export function deleteSavedView(id: string) {
  return apiDelete<{ deleted: boolean }>(`/leads/saved-views/${id}`)
}

/** A record that may be the same person as the lead on screen. */
export interface DuplicateCandidate {
  id: string
  name: string
  phone: string | null
  email: string | null
  status: string | null
  platform: string | null
  campaign: string | null
  created_at: string | null
  /** Why it was suggested: provider_lead_id, email or phone. Never a name. */
  reasons: Array<'provider_lead_id' | 'email' | 'phone'>
}

export function fetchDuplicates(leadId: string) {
  return apiGet<{ duplicates: DuplicateCandidate[] }>(`/leads/${leadId}/duplicates`)
}

/** Other records that repeat this number, email or submission: only those the viewer may open. Read only; merging stays with managers. */
export interface SameNumber { items: DuplicateCandidate[]; total: number; can_merge: boolean }

export function fetchSameNumber(leadId: string) {
  return apiGet<SameNumber>(`/leads/${leadId}/same-number`)
}

/** The same person's leads in other projects: each its own opportunity, never merged. */
export interface PersonOpportunity { id: string; project: string | null; project_id: string | null; status: LeadStatus | null; created_at: string | null }

export function fetchPersonOpportunities(leadId: string): Promise<PersonOpportunity[] & { total: number }> {
  return apiGet<{ opportunities: PersonOpportunity[]; total?: number }>(`/leads/${leadId}/opportunities`).then((d) => Object.assign(d.opportunities, { total: d.total ?? d.opportunities.length }))
}

export interface PersonReservation { id: string; status: string; expires_at: string | null; amount: number | null; project: { id: string; name: string } | null; property: { id: string; title: string | null } | null }

export function fetchLeadReservations(leadId: string) {
  return apiGet<PersonReservation[]>('/reservations', { lead_id: leadId, per_page: 100 })
}

export interface PersonSale { id: string; project: string | null; amount: number | null; won_at: string | null; owner: string | null }

export function fetchPersonSales(leadId: string) {
  return apiGet<{ sales: PersonSale[] }>(`/leads/${leadId}/sales`).then((d) => d.sales)
}

export function mergeLead(leadId: string, duplicateId: string) {
  return apiPost<{ lead: Lead; moved: Record<string, number> }>(`/leads/${leadId}/merge`, { duplicate_id: duplicateId })
}

export interface LeadRegistration {
  provider: string | null
  form: string | null
  campaign: string | null
  adset: string | null
  ad: string | null
  received_at: string | null
  was_duplicate: boolean
  /** The name and number as this registration wrote them; absent when the form did not ask. */
  written_as?: { name?: string; phone?: string }
  answers: { field: string; value: string }[]
}

/** Every time this person registered, each with its own form, campaign, ad and answers; never merged into one. Newest first. */
export function fetchLeadRegistrations(id: string) {
  return apiGet<{ registrations: LeadRegistration[] }>(`/leads/${id}/source-answers`).then((r) => r.registrations)
}
