import { apiDelete, apiGet, apiPatch, apiPost, apiPut } from '@/lib/api'

/**
 * Rules the workspace writes, and the vocabulary it may write them in.
 *
 * The vocabulary comes from the server rather than being restated here. The
 * API rejects anything outside a closed list, so a builder that offered a
 * field the server does not know would produce a rule the customer cannot
 * save — and the obvious place for those two lists to drift apart is exactly
 * here.
 */
export interface AutomationSchema {
  triggers: string[]
  fields: string[]
  operators: string[]
  condition_matches?: string[]
  actions: string[]
  stages: string[]
  /**
   * The values a field accepts, where they are a closed set.
   *
   * Only some fields appear here — a city or a campaign name has no list. The
   * ones that do get a picker rather than a text box, because a condition on
   * `last_outcome` typed as "no answer" instead of `no_answer` saves, runs,
   * matches nothing and reports no error.
   */
  field_values?: Record<string, string[]>
  /** The product's own names for the moments, and the trigger each one is. */
  vocabulary?: Array<{ event: string; trigger: string; aliases: string[]; label: string }>
}

export interface RuleCondition {
  field: string
  operator: string
  value?: unknown
}

/** A bracket of conditions with its own all/any — "(Riyadh or Jeddah) and budget over a million". One level deep. */
export interface RuleConditionGroup {
  group: 'all' | 'any'
  conditions: RuleCondition[]
}

export type RuleConditionItem = RuleCondition | RuleConditionGroup

export const isGroup = (item: RuleConditionItem): item is RuleConditionGroup => 'group' in item

/** Every plain condition, groups opened — for summaries that only need to know what a rule looks at. */
export const flatConditions = (items: RuleConditionItem[]): RuleCondition[] =>
  items.flatMap((item) => (isGroup(item) ? item.conditions : [item]))

export interface RuleAction {
  type: string
  [key: string]: unknown
}

/** The timetable of an agent: a rule whose trigger is `lead.schedule`. Hour and weekday are the workspace's own. */
export interface RuleSchedule {
  frequency: 'hourly' | 'daily' | 'weekly'
  hour?: number
  /** 0 is Sunday. */
  weekday?: number
  /** The same lead is not acted on again by this agent for this many days. */
  repeat_after_days?: number
}

export const SCHEDULE_TRIGGER = 'lead.schedule'

export interface AutomationRule {
  schedule?: RuleSchedule | null
  id: string
  name: string
  trigger: string
  is_enabled: boolean
  /** auto: do it · recommend: tell the owner · monitor: only record it. */
  mode?: 'auto' | 'recommend' | 'monitor'
  template_key?: string | null
  /** How it last ran, for the table's result column. */
  last_run?: { outcome: 'applied' | 'skipped' | 'failed'; at: string } | null
  stats?: { applied: number; failed: number }
  /** The project its conditions name, if any. */
  project?: string | null
  priority: number
  stops_processing: boolean
  /** The most actions this rule may carry out in a day; null means no ceiling. */
  daily_action_cap?: number | null
  /** Live rules this one can get in the way of, named by the server from the rules themselves. */
  conflicts?: { kind: 'duplicate_message' | 'competing_assign' | 'competing_stage' | 'shadowed'; audience: 'same_audience' | 'may_overlap'; channel: 'whatsapp' | 'email' | null; with: { id: string; name: string } }[]
  /** What the ceiling has used so far today (only when one is set). */
  cap_today?: { cap: number; used: number; left: number } | null
  conditions: RuleConditionItem[]
  /** 'all' (every condition) or 'any' (one is enough). */
  condition_match?: string
  actions: RuleAction[]
  /** The otherwise branch: what to do when the conditions do not hold. Empty means skip. */
  else_actions?: RuleAction[]
  times_matched: number
  last_matched_at: string | null
  runs_count: number | null
  created_at: string | null
}

export interface RuleTemplate {
  key: string
  name: string
  description: string
  trigger: string
  priority: number
  schedule?: RuleSchedule
  conditions: RuleCondition[]
  actions: RuleAction[]
  installed: boolean
}

export interface RulePreview {
  sampled: number
  would_match: number
  examples: { id: string; full_name: string; status: string | null }[]
}

/** "If this rule had run over the last seven days" — nothing is executed. */
export interface RuleSimulation {
  days: number
  mode: string
  trigger_events: number
  capped: boolean
  leads_affected: number
  messages: { whatsapp: number; email: number; files: number; total: number; held: Record<string, number> }
  stage_changes: { total: number; to: Record<string, number> }
  escalations: number
  notifications: number
  other: Record<string, number>
  /** Of the leads affected: those that did qualify, and what the workspace's own history suggests. */
  qualified: { already: number; estimated: number | null; rate_with_message: number | null; rate_without: number | null; reason: 'not_enough_history' | null }
  by_day: { date: string; leads: number; messages: number }[]
  examples: { id: string; name: string; status: string | null; at: string; would: string[] }[]
  /** Every lead counted in leads_affected, up to a cap: the number is the length of this list. */
  lead_list?: { id: string; name: string; status: string | null; at: string; would: string[] }[]
  lead_list_capped?: boolean
  basis: 'history'
}

export type SimulationDays = 7 | 30

/** The ceilings a rule is offered, as chips; null is "no ceiling". */
export const CAP_CHOICES = [25, 50, 100, 250, 500] as const

/** One rule against one lead, as it stands now. Nothing is sent. */
export interface DryRun {
  lead: { id: string; name: string; status: string | null }
  trigger: string
  mode: 'auto' | 'recommend' | 'monitor'
  match: 'all' | 'any'
  conditions: Array<{ index: number; passed: boolean; group: string | null; field: string | null; operator: string | null; value: unknown; reason: string | null }>
  matched: boolean
  /** then: the actions · else: the otherwise branch · none: nothing runs. */
  branch: 'then' | 'else' | 'none'
  steps: Array<{
    index: number
    type: string
    text: string
    channel: 'whatsapp' | 'email' | null
    delay_minutes: number
    effect: 'run' | 'wait' | 'log_only' | 'ask_owner'
    held: { verdict: 'block' | 'defer'; code: string | null; reason: string | null; until: string | null } | null
  }>
  cap: { cap: number | null; used: number; left: number | null; reached: boolean }
  lead_closed: boolean
  sends_nothing: true
}

export function dryRunRule(ruleId: string, leadId: string) {
  return apiGet<{ dry_run: DryRun }>(`/automation/rules/${ruleId}/dry-run/${leadId}`)
}

/** The pretend lead's facts and the pretend event a draft is tried against. Nothing here is a real person. */
export interface DraftSample {
  status?: string
  platform?: string
  has_phone?: boolean
  has_replied?: boolean
  was_contacted?: boolean
  minutes_since_created?: number
}

export function dryRunDraft(draft: Record<string, unknown>, sample: DraftSample, event: { outcome?: string } = {}) {
  return apiPost<{ dry_run: DryRun & { draft: true } }>('/automation/dry-run', { ...draft, sample, event })
}

export function simulateRule(id: string, days: SimulationDays = 7) {
  return apiGet<{ simulation: RuleSimulation }>(`/automation/rules/${id}/simulate`, { days })
}

export interface AppliedAction {
  ok: boolean
  type: string
  description: string
}

export interface AutomationRun {
  id: number
  rule: { id: string; name: string } | null
  trigger: string
  outcome: 'applied' | 'skipped' | 'failed'
  reason: string | null
  /**
   * What each action did, as the executor reported it. Objects, not strings:
   * the backend returns `{ok, type, description}` so the trace can show the
   * prose and still mark a step that failed. A declared `string[]` here type
   * checked perfectly and crashed the component at runtime.
   */
  applied_actions: AppliedAction[] | null
  correlation_id: string | null
  duration_ms: number | null
  created_at: string | null
}

export interface AutomationInsights {
  summary: { runs: number; applied: number; failed: number; actions: number; days: number; estimated_manual?: { actions: number; minutes: number } }
  daily: { date: string; applied: number; skipped: number; failed: number }[]
  by_rule: { rule: string; applied: number; skipped: number; failed: number }[]
}

export function fetchInsights(days = 30) {
  return apiGet<AutomationInsights>('/automation/insights', { days })
}

export function fetchSchema() {
  return apiGet<AutomationSchema>('/automation/schema')
}

export function fetchRules() {
  return apiGet<{ rules: AutomationRule[] }>('/automation/rules')
}

export function fetchTemplates() {
  return apiGet<{ templates: RuleTemplate[] }>('/automation/templates')
}

export function installTemplate(key: string) {
  return apiPost<{ rule: AutomationRule }>(`/automation/templates/${key}`)
}

export function createRule(payload: Record<string, unknown>) {
  return apiPost<{ rule: AutomationRule }>('/automation/rules', payload)
}

export function updateRule(id: string, payload: Record<string, unknown>) {
  return apiPatch<{ rule: AutomationRule }>(`/automation/rules/${id}`, payload)
}

export function deleteRule(id: string) {
  return apiDelete(`/automation/rules/${id}`)
}

/** How many open leads a set of conditions matches right now (the builder's live strip). Nothing is sent. */
export interface MatchNow {
  count: number
  scanned: number
  /** Past the scan bound: read as "at least". */
  capped: boolean
  examples: { id: string; full_name: string; status: string | null }[]
}

export function previewMatchNow(payload: { conditions: unknown[]; condition_match: string }) {
  return apiPost<MatchNow>('/automation/match-preview', payload)
}

/** Every rule's "matches now", one scan for all; the same set `/leads?rule_match=<id>` opens. */
export function fetchMatchCounts() {
  return apiGet<{ counts: Record<string, { count: number; capped: boolean }>; scanned: number; capped: boolean }>('/automation/match-counts')
}

export function previewRule(id: string) {
  return apiGet<RulePreview>(`/automation/rules/${id}/preview`)
}

/** An action a rule promised for later, and has not done yet. */
export interface ScheduledAction {
  id: string
  rule_name: string
  type: string
  run_at: string
  status: 'pending' | 'done' | 'cancelled' | 'failed'
  outcome: string | null
  correlation_id: string | null
}

export function fetchRunsForLead(leadId: string) {
  return apiGet<{ runs: AutomationRun[]; scheduled: ScheduledAction[] }>(
    `/leads/${leadId}/automation-runs`,
  )
}

export function cancelScheduledAction(id: string) {
  return apiDelete(`/scheduled-actions/${id}`)
}

/**
 * Copying a rule is how a second one gets written: the fields that matter are
 * the conditions, and retyping six of them to change one is where the mistake
 * goes in.
 */
export function duplicateRule(id: string) {
  return apiPost<{ rule: AutomationRule }>(`/automation/rules/${id}/duplicate`, {})
}

/* ----------------------------------------------------------- the centre */

export interface SummaryCard {
  value: number
  previous: number | null
  change: number | null
}

export interface AutomationSummary {
  days: number
  cards: Record<'all_actions' | 'auto_contacted' | 'follow_ups' | 'qualified' | 'appointments' | 'needs_human' | 'failed' | 'inactive_rules', SummaryCard>
  success_rate: number | null
  /** The ring's figure had set-up gaps (a mailbox login, an unconnected number, a project with no files) counted as failures. */
  success_rate_with_setup?: number | null
  failures?: { total: number; setup: number; consent: number; delivery: number; by_reason: import('@/features/messaging').FailureGroup[] }
  qualification: Record<string, number>
  follow_up_trend: { date: string; value: number }[]
  human_vs_automated: { date: string; automated: number; human: number }[]
  funnel: { key: string; count: number }[]
  workload?: { share: number | null; automated: number; human: number; estimated_minutes: number | null; estimated_actions: number; estimate: boolean }
}

export function fetchAutomationSummary(days = 7) {
  return apiGet<AutomationSummary>('/automation/summary', { days })
}

export type HistoryResult = 'completed' | 'waiting' | 'failed' | 'skipped' | 'needs_human' | 'recovered'

/** How many tries a step gets in all before it ends failed; the server's `Retries::MAX_ATTEMPTS`. */
export const MAX_ATTEMPTS = 4

export interface HistoryEntry {
  id: string
  at: string | null
  lead: { id: string; name: string; score: number } | null
  rule: string | null
  rule_id: string | null
  action: string
  action_words: string
  channel: 'whatsapp' | 'email' | 'team' | 'call' | null
  mode: string
  before: string | null
  after: string | null
  result: HistoryResult
  description: string | null
  can_approve?: boolean
  can_retry?: boolean
  /** Tries so far (1 when it never failed), when the next automatic try is due, and every earlier one. */
  attempts?: number
  next_retry_at?: string | null
  failure_group?: string | null
  attempt_trail?: Array<{ attempt: number | null; at: string | null; group: string | null }>
  /** Why a failed step failed and whose move it is; null for every other result. */
  reason?: { group: import('@/features/messaging').Reason; kind: import('@/features/messaging').ReasonKind; actor: import('@/features/messaging').Actor } | null
}

export function decideHistory(id: string, decision: 'approve' | 'ignore' | 'retry') {
  return apiPost<{ result: HistoryResult; description: string | null }>(`/automation/history/${id}/${decision}`)
}

export function toggleRoutine(key: string, isActive: boolean) {
  return apiPatch<{ is_active: boolean }>(`/automation/routines/${key}`, { is_active: isActive })
}

export function fetchHistory(params: { result?: HistoryResult | ''; page?: number; rule?: string; lead?: string; reason?: string; window?: number; pending?: number }) {
  return apiGet<{ entries: HistoryEntry[]; meta: { current_page: number; last_page: number; total: number } }>(
    '/automation/history',
    Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== '')),
  )
}

export interface ScoringValue {
  value: number
  default: number
  custom: boolean
}

export function fetchProjectScoring(projectId: string) {
  return apiGet<{ scoring: Record<string, ScoringValue> }>(`/projects/${projectId}/scoring`)
}

export function updateProjectScoring(projectId: string, values: Record<string, number | null>) {
  return apiPatch<{ scoring: Record<string, ScoringValue> }>(`/projects/${projectId}/scoring`, values)
}

export interface RoutineRow {
  key: string
  kind: 'system' | 'agent'
  /** A word for system routines (continuous, hourly…), a cron line for agents'. */
  cadence: string
  last_run_at: string | null
  status: 'ok' | 'failed' | 'not_run'
  agent: string | null
  is_active?: boolean
}

export function fetchRoutines() {
  return apiGet<{ routines: RoutineRow[] }>('/automation/routines')
}

export interface PackStep {
  key:
    | 'service' | 'language' | 'brochure' | 'whatsapp_template' | 'email_template' | 'qualification' | 'sales_team'
    | 'sla' | 'scoring' | 'cadence' | 'quiet_hours'
  done: boolean
  detail: string | null
}

export interface AutomationPackStatus {
  steps: PackStep[]
  done: number
  total: number
  journey_on: boolean
  /** Whether automation may contact this project's leads at all. */
  active: boolean
  settings: { cadence: Cadence; sla_minutes: number | null; quiet_hours: { enabled: boolean; start?: string; end?: string } | null }
}

export type Cadence = 'gentle' | 'standard' | 'intensive'

export interface PackAnswers {
  service?: string
  language?: string
  cadence?: Cadence
  sla_minutes?: number | null
  quiet_hours?: { enabled: boolean; start?: string; end?: string } | null
}

export function fetchAutomationPack(projectId: string) {
  return apiGet<{ pack: AutomationPackStatus }>(`/projects/${projectId}/automation-pack`)
}

export function completeAutomationPack(projectId: string, answers: PackAnswers) {
  return apiPost<{ pack: AutomationPackStatus }>(`/projects/${projectId}/automation-pack`, answers)
}

/** One press: complete the pack, switch the journey on, and let this project's leads be contacted. */
export function activateAutomationPack(projectId: string, answers: { service?: string; language?: string } = {}) {
  return apiPost<{ pack: AutomationPackStatus }>(`/projects/${projectId}/automation-pack/activate`, answers)
}

export function pauseAutomationPack(projectId: string) {
  return apiPost<{ pack: AutomationPackStatus }>(`/projects/${projectId}/automation-pack/pause`, {})
}

/** Every line the product draws, as the project sees it: the value in force and where it comes from. */
export const THRESHOLD_KEYS = ['hot_from', 'warm_from', 'priority_from', 'high_value_from', 'sla_minutes', 'stalled_after_days', 'stalled_stage_factor', 'max_contacts_per_day', 'cooldown_minutes', 'sla_hot_minutes', 'sla_interested_minutes', 'sla_visit_minutes', 'sla_reservation_minutes'] as const
export type ThresholdKey = (typeof THRESHOLD_KEYS)[number]

export interface ThresholdValue {
  value: number
  source: 'project' | 'workspace' | 'default'
  workspace: number
  default: number
}

export type Thresholds = Record<ThresholdKey, ThresholdValue>

export function fetchProjectThresholds(projectId: string) {
  return apiGet<{ thresholds: Thresholds }>(`/projects/${projectId}/thresholds`)
}

/** A null clears the override and puts the workspace's value back. */
export function updateProjectThresholds(projectId: string, values: Partial<Record<ThresholdKey, number | null>>) {
  return apiPatch<{ thresholds: Thresholds }>(`/projects/${projectId}/thresholds`, values)
}

/** The follow-up sequence: how many times and how far apart a lead is tried before it goes to the manager. */
export interface ContactSequence {
  id: string | null
  is_enabled: boolean
  first_due_minutes: number
  gaps: number[]
  max_attempts: number
  working_hours_only: boolean
  missed_grace_minutes: number
  max_missed: number
  version: number
  /** The wording a rep is offered on WhatsApp; null means the product's own. */
  message_template: string | null
  opt_out_footer: string | null
  /** One wording per attempt (index 0 is attempt 1); null where the general wording applies. */
  step_messages: (string | null)[]
  placeholders: string[]
  /** Made-up customer, so it is always labelled a sample. */
  preview: { text: string | null; footer: string; sample: boolean }
  defaults: { message_template: string; opt_out_footer: string }
  /** Minutes, inclusive, as the server enforces them. */
  limits: { first_due: [number, number]; gap: [number, number]; gaps: [number, number]; attempts: [number, number]; template: number; footer: number }
}

export type SequenceStatus = 'active' | 'completed' | 'stopped' | 'exhausted' | 'failed'

export interface SequenceRun {
  id: string
  status: SequenceStatus
  stop_reason: string | null
  attempts: number
  missed: number
  next_due_at: string | null
  last_error: string | null
  lead: { id: string | null; name: string | null }
}

export const fetchSequence = () => apiGet<{ sequence: ContactSequence; stats: Record<SequenceStatus, number> }>('/automation/sequence')

export const saveSequence = (patch: Partial<Omit<ContactSequence, 'id' | 'version' | 'preview' | 'defaults' | 'limits'>>) => apiPut<{ sequence: ContactSequence }>('/automation/sequence', patch)

export const fetchSequenceRuns = (status = '') => apiGet<{ runs: SequenceRun[] }>('/automation/sequence/runs', status ? { status } : {})

export const retrySequenceRun = (id: string) => apiPost<{ run: { id: string; status: string } }>(`/automation/sequence/runs/${id}/retry`, {})
