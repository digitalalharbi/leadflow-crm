export interface ApiEnvelope<T> {
  success: boolean
  data: T
  message: string | null
  errors: Record<string, string[]> | null
  meta?: PaginationMeta
}

export interface PaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
}

/*
 * The pipeline stages, then the two outcomes a lead exits through. `invalid`
 * and `no_response` are deliberately not board columns: nothing is waiting in
 * them, so offering them as a drop target would invite someone to treat an exit
 * as progress.
 */
export type LeadStatus =
  | 'new' | 'contacted' | 'replied' | 'qualified' | 'appointment' | 'negotiation'
  | 'won' | 'lost'
  | 'invalid' | 'no_response'
export type LeadTemperature = 'hot' | 'warm' | 'cold'

/** One word for how seriously to take a lead, with the reason as a translation key. */
export type ClassificationKey = 'new' | 'cold' | 'warm' | 'hot' | 'priority' | 'qualified' | 'unqualified'
export interface Classification {
  key: ClassificationKey
  reason: string
}
export type UserRole =
  | 'super_admin' | 'admin' | 'manager' | 'sales'
  | 'marketing_manager' | 'sales_manager' | 'project_manager' | 'finance' | 'client_viewer' | 'broker_viewer'

export interface Branding {
  /** The workspace's own names for the fixed sales stages, by stage key. */
  stage_labels?: Record<string, string>
  tenant_id: string
  slug: string
  company_name: string
  system_name: string | null
  logo_url: string | null
  login_logo_url: string | null
  login_background_url: string | null
  favicon_url: string | null
  primary_color: string
  secondary_color: string
  support_email: string | null
  support_phone: string | null
  locale: 'ar' | 'en'
  currency: string
  timezone: string
}

export interface User {
  id: string
  name: string
  email: string
  /** The inbox answered. An unproven address links to no other company. */
  email_verified?: boolean
  google_linked?: boolean
  home?: string
  role: UserRole
  phone: string | null
  avatar_url: string | null
  is_active: boolean
  /** When they are back. Null means they are here. */
  away_until?: string | null
  /** What this person may do (`resource.action`) — sent with the session; absent only on a half-built session object. */
  permissions?: string[]
  /** Kinds of data the API will not send them: contacts, spend, revenue. */
  hidden_data?: ('contacts' | 'spend' | 'revenue')[]
  /** Pieces of the interface switched off for this person (keys like `dashboard.kpi.revenue`). Absent: none. */
  hidden_elements?: string[]
  /** Outside the company (a client, a broker): the working screens are refused whatever the matrix says. Absent: decided by the role name. */
  external?: boolean
  /** The role the workspace built for them (its id), when it is not a built-in one. */
  access_role?: string | null
  /** The projects a project-scoped role was given (uuids); null for everyone else. */
  project_scope?: string[] | null
  /** On a user in the team list: the projects that person was given. */
  project_ids?: string[]
  /** A manager-type role: every project (true) or only `project_ids` (false). */
  all_projects?: boolean
  /** When they last did anything in the app. */
  last_active_at?: string | null
  /** On a broker login: the partner whose leads and links are all they see. */
  partner?: { id: string; name: string } | null
  /** Cities this rep sells in. Empty means every city. */
  covers_cities?: string[]
  /** Which kinds of deal this rep takes (`buy`, `rent`). Empty means every kind. */
  handles?: ('buy' | 'rent')[]
  /** How many leads they take for every one an ordinary rep takes. */
  assignment_weight?: number
  /** A ceiling of open leads; empty means none. */
  max_open_leads?: number | null
  /** The person's own working days (ISO, 1 = Monday) and hours; empty means the workspace's. */
  work_days?: number[] | null
  work_starts_at?: string | null
  work_ends_at?: string | null
  /**
   * Languages this rep can sell in. Empty means every language — it is a claim
   * that narrows, not a permission. Distinct from `locale`, which is their own
   * choice of interface language.
   */
  speaks?: string[]
  locale: string | null
  last_login_at: string | null
  created_at: string
  leads_count?: number
}

export interface Ref {
  id: string
  name: string
}

export interface LeadListItem {
  qualification_status?: QualificationStatus
  qualification_source?: 'rule' | 'manual' | null
  id: string
  interest_level?: string
  interest_score?: number
  full_name: string
  phone: string | null
  whatsapp: string | null
  /**
   * The language to expect on the call, read off the number's country code.
   * Null means the number says nothing — see the backend PhoneLanguage.
   */
  language: string | null
  email: string | null
  city: string | null
  product_id?: string | null
  country?: string | null
  region?: string | null
  geo_source?: 'stated_form' | 'stated_source' | 'stated_customer' | 'phone_prefix_inferred' | null
  geo_precision?: 'country' | 'region' | 'city' | null
  status: LeadStatus
  /** Hot, and the one to call first. */
  is_priority?: boolean
  /** The team's own labels — "VIP", "investor". */
  tags?: string[]
  /** null: never reached by automation · nurturing: the journey is talking to them · handed_off: a person's turn. */
  automation_state?: 'nurturing' | 'handed_off' | null
  /** Why it became a person's turn: replied, qualified, no_reply, unreached… */
  needs_human_reason?: string | null
  classification?: Classification
  wrong_fit?: boolean
  /** What to do with it and how soon. Only on the leads list. */
  next_action?: { action: string; urgency: 'critical' | 'high' | 'medium' | 'low'; reason: string }
  /** Health 0–100 when the list was computed with it. */
  health?: { value: number; level: 'high' | 'medium' | 'low' } | null
  temperature: LeadTemperature
  score: number
  /** What a person expects the deal to close for; null when nobody entered one. */
  expected_value?: number | null
  platform: string | null
  campaign_name: string | null
  project: Ref | null
  assignee: Ref | null
  next_follow_up_at: string | null
  /** When anybody — a rep or automation — last reached them. */
  last_contact_at?: string | null
  /** The first-contact clock while it still runs; null once somebody reached the lead. */
  sla?: { target_minutes: number; elapsed_minutes: number; breached: boolean } | null
  is_overdue: boolean
  created_at: string
}

export interface Lead extends LeadListItem {
  first_name: string | null
  last_name: string | null
  phone_normalized: string | null
  /**
   * The language to expect on the call, read off the number's country code.
   * Null means the number says nothing, which the interface shows as nothing
   * rather than as a guess.
   */
  language: string | null
  source: string | null
  campaign_id: string | null
  adset_id: string | null
  adset_name: string | null
  ad_id: string | null
  ad_name: string | null
  form_name: string | null
  provider: string | null
  budget_min: number | null
  budget_max: number | null
  purchase_purpose: string | null
  payment_method: string | null
  financing_status: string | null
  preferred_property_type: string | null
  preferred_location: string | null
  purchase_timeline: string | null
  last_contact_at: string | null
  won_at: string | null
  /** What the deal closed for. Null is "nobody recorded it", not "worth zero". */
  deal_value: number | null
  lost_at: string | null
  lost_note: string | null
  lost_reason: { id: string; label: string } | null
  re_engaged_count: number
  custom_fields: CustomFieldValue[]
  updated_at: string

  qualification_status: QualificationStatus
  qualified_at: string | null
  qualification_reason?: string | null
  qualification_note?: string | null
  qualification_criteria?: QualificationCriterion[] | null
  appointment_interest: boolean | null
  /** How interested they are, from what they do — apart from how good a fit (score). */
  interest_level?: string
  interest_score?: number
  interest_override?: 'interested' | 'not_interested' | null
  interest_signals?: { key: string; points: number; count?: number }[]
  /** Real estate facts: what they want, where, how big, and how they want to be reached. */
  transaction_type?: 'buy' | 'rent' | 'invest' | null
  preferred_district?: string | null
  preferred_unit_type?: string | null
  consent_note?: string | null
  bedrooms?: number | null
  area_sqm?: number | null
  nationality?: string | null
  preferred_channel?: 'whatsapp' | 'call' | 'email' | null
  reservation_intent?: boolean
  interested_property_id?: string | null
  first_contact_at: string | null
  first_response_at: string | null
  /** Hot, and the one to call first. Not a fourth temperature. */
  is_priority?: boolean
  /** The project's own questions say this is not a buyer for it. */
  wrong_fit?: boolean
  whatsapp_opt_out_at: string | null
  /** The provider said this address does not exist. */
  email_bounced_at?: string | null
  email_opt_out_at: string | null
}

export type QualificationStatus = 'unqualified' | 'partially_qualified' | 'qualified' | 'not_qualified' | 'needs_review' | 'unreachable'

/** One rule's finding for a lead: matched, plainly failed, or not known yet (never guessed). */
export interface QualificationCriterion { key: string; mode: 'required' | 'optional'; state: 'match' | 'no_match' | 'unknown'; detail: string | null }

export type MessageStatus = 'pending' | 'sent' | 'delivered' | 'read' | 'failed' | 'received'

export interface LeadMessage {
  id: string
  direction: 'outbound' | 'inbound'
  channel: 'whatsapp' | 'sms' | 'email'
  message_type: string
  template_name: string | null
  /** Set on email only. */
  subject?: string | null
  body: string | null
  status: MessageStatus
  /** Sent by the system (a rule or an auto-reply), not by a person on the team. */
  automated?: boolean
  scheduled_for?: string | null
  /** Held back by quiet hours: the message waits for `until`, it is not lost. */
  deferred?: { code: 'quiet_hours'; until: string | null; from?: string | null } | null
  sent_at: string | null
  delivered_at: string | null
  read_at: string | null
  failed_at: string | null
  failure_code: string | null
  failure_reason: string | null
  /** Failed outbound only: whose move it is, and whether a person may send it again. */
  failure?: { group: import('@/features/messaging').Reason; kind: import('@/features/messaging').ReasonKind; actor: import('@/features/messaging').Actor } | null
  can_retry?: boolean
  /** Email only: where the delivery stands. A bounce is never "sent". */
  delivery?: 'received' | 'bounced' | 'failed' | 'queued' | 'sent' | 'delivered' | 'opened' | null
  /** Email only: the connected mailbox it left from or arrived in. */
  via?: string | null
  sent_by?: { id: string; name: string } | null
  created_at: string
}

export interface MessageTemplate {
  id: string
  name: string
  /** Email templates only. */
  subject?: string | null
  body: string
  /** Email templates only: how the message looks. */
  design?: { accent?: string | null; heading?: string | null; button_label?: string | null; button_url?: string | null; show_logo?: boolean } | null
  channel: string
  is_active: boolean
  sort_order: number
  /** The Meta-approved twin of this message, if the workspace registered one. */
  meta_template_name: string | null
  meta_language: string | null
  /** The lead fields that fill {{1}}, {{2}}, … in the approved template, in order. */
  meta_parameters: string[]
  /** Whether this message may open a conversation, rather than only answer one. */
  can_start_conversation: boolean
  /** What a journey asks for: welcome, qualification, reminder, nurture… */
  purpose: string | null
  /** Narrow who it is for; empty means anyone. */
  project_id: string | null
  project_name: string | null
  language: string | null
  stage: string | null
  audience: string | null
  /** Where Meta's approval stands (WhatsApp only); null is a template registered before it was tracked. */
  approval_status?: 'draft' | 'pending' | 'approved' | 'rejected' | null
  approval_reason?: string | null
  /** WSLA's own answer on this name and language; absent on other providers. */
  provider_validation?: TemplateValidation
  /** The names of the rules that write with this message. */
  used_by_rules?: string[]
  library_key?: string | null
}

/** Why a lead scores what it scores — one entry per rule that fired. */
export interface ScoreReason {
  key: string
  label: string
  points: number
}

export interface ScoreBreakdown {
  score: number
  temperature: LeadTemperature
  reasons: ScoreReason[]
}

export interface QualificationOption {
  value: string
  label: string
}

export interface QualificationOptions {
  transaction_type: QualificationOption[]
  preferred_channel: QualificationOption[]
  purchase_purpose: QualificationOption[]
  payment_method: QualificationOption[]
  financing_status: QualificationOption[]
  purchase_timeline: QualificationOption[]
}

export interface QualificationInput {
  purchase_purpose?: string | null
  budget_min?: number | null
  budget_max?: number | null
  payment_method?: string | null
  financing_status?: string | null
  preferred_property_type?: string | null
  preferred_location?: string | null
  purchase_timeline?: string | null
  appointment_interest?: boolean | null
  transaction_type?: string | null
  preferred_district?: string | null
  preferred_unit_type?: string | null
  consent_note?: string | null
  bedrooms?: number | null
  area_sqm?: number | null
  nationality?: string | null
  preferred_channel?: string | null
  reservation_intent?: boolean | null
}

/** Status is derived from what is filled in, so the UI never guesses. */
export interface WhatsappSettings {
  status: 'connected' | 'not_connected' | 'configuration_required' | 'error'
  mode: 'live' | 'mock'
  can_send: boolean
  is_active: boolean
  provider: 'meta' | 'wsla'
  has_wsla_token: boolean
  wsla_token_locked?: boolean
  wsla_token_last4: string | null
  phone_number_id: string | null
  business_account_id: string | null
  has_access_token: boolean
  has_app_secret: boolean
  has_verify_token: boolean
  webhook_url: string
  /** Where the channel really stands, computed on the server from recorded facts. */
  channel_state?: WhatsappChannelState
  last_error: string | null
  last_synced_at: string | null
}

export type WhatsappChannelState =
  | 'not_configured' | 'awaiting_approval' | 'connection_tested' | 'ready_to_send' | 'receive_tested' | 'failed'

/** What the provider said when this template was last checked; null means never checked. */
export type TemplateValidation = 'validated' | 'invalid' | 'unproven' | null

export interface ProviderTemplate {
  name: string
  language: string | null
  status?: string | null
  message_uuid: string | null
  validation: TemplateValidation
  approval_status: 'draft' | 'pending' | 'approved' | 'rejected' | null
}

export interface WhatsappReview {
  uuid: string
  reference: string | null
  reason: string
  message_type: string | null
  template_name: string | null
  detail: string | null
  since: string | null
}

export type FollowUpOutcome =
  | 'replied' | 'no_answer' | 'interested' | 'not_interested' | 'callback' | 'appointment'

export interface CampaignQualityRow {
  platform: string
  campaign: string
  leads: number
  contacted: number
  replied: number
  qualified: number
  hot: number
  appointments: number
  won: number
  lost: number
  contact_rate: number
  reply_rate: number
  qualification_rate: number
  appointment_rate: number
  win_rate: number
  /*
   * Null, not zero, when nobody has entered what this campaign cost. A
   * campaign that has not been costed is not free, and 0.00 beside a real
   * 41.20 invites exactly the wrong conclusion about which one to scale.
   */
  spend: number | null
  cost_per_lead: number | null
  /** Null when the campaign qualified nobody: the cost of nothing is not a rate. */
  cost_per_qualified: number | null
  /** What the won deals closed for. Null when nobody recorded any value. */
  revenue: number | null
  /*
   * Return on ad spend. Zero means the campaign sold nothing, which is a
   * finding. Null means its sales were never valued, which is not — and the
   * two deserve opposite decisions.
   */
  roas: number | null
}

export interface CampaignSpend {
  id: number
  platform: string
  campaign_name: string
  spend_date: string
  amount: number
  currency: string
  source: string
}

export interface SalesPerformance {
  counts: {
    leads: number; contacted: number; replied: number; qualified: number
    hot: number; appointments: number; won: number; lost: number
  }
  rates: {
    contact_rate: number | null; reply_rate: number | null; qualification_rate: number | null
    appointment_rate: number | null; win_rate: number | null
  }
  timing: {
    avg_first_contact_seconds: number | null
    avg_first_reply_seconds: number | null
  }
}

export interface CustomFieldValue {
  key: string
  label: string
  type: string
  value: string | null
}

export interface LeadActivity {
  id: string
  type: string
  description: string | null
  meta: Record<string, unknown> | null
  user: Ref | null
  created_at: string
}

export interface LeadNote {
  id: string
  body: string
  user: Ref | null
  created_at: string
}

export interface FollowUp {
  id: string
  due_at: string
  note: string | null
  status: 'pending' | 'completed' | 'cancelled'
  outcome: FollowUpOutcome | null
  outcome_note: string | null
  completed_at: string | null
  is_overdue: boolean
  lead: {
    id: string
    full_name: string
    phone: string | null
    whatsapp: string | null
    status: LeadStatus
    temperature: LeadTemperature
  } | null
  assignee: Ref | null
  created_at: string
}

export interface Project {
  id: string
  name: string
  developer_name: string | null
  location: string | null
  starting_price: number | null
  status: 'active' | 'paused' | 'sold_out'
  notes: string | null
  /** The sales template this project runs on (`real_estate`), or null for the general CRM. */
  sales_template?: string | null
  /** The company this project belongs to; null means the holding's own. */
  company?: { id: string; name: string; color: string | null } | null
  /**
   * The reps who work this project. Empty means anybody — the routing only
   * engages once somebody says a project has a team.
   */
  team?: { id: string; name: string }[]
  leads_count?: number
  created_at: string
}

/** The funnel metrics a project card shows, keyed to the project's uuid. */
export interface ProjectMetrics {
  id: string
  leads: number
  qualified: number
  appointments: number
  won: number
  qualification_rate: number
  /** Hot, open. */
  hot?: number
  priority?: number
  /** New and untouched past the workspace's own first-contact target. */
  awaiting_contact?: number
  /** Fourteen days of arrivals, oldest first. */
  trend?: number[]
  files?: number
  questions?: number
}

export interface ChartPoint {
  key: string
  count: number
  /** The stored spellings behind this count, when one key stands for several (snap and snapchat). */
  values?: string[]
}

export interface DashboardData {
  /** Median hours per funnel step, for the leads that actually made it. */
  velocity: { step: string; median_hours: number | null; count: number }[]
  /** One point per day, each event counted on the day it happened. */
  timeline: { date: string; leads: number; qualified: number; won: number }[]
  summary: {
    total_leads: number
    new: number
    contacted: number
    qualified: number
    appointments: number
    won: number
    lost: number
    /** Null when there are no leads: shown as a dash, never as 0%. */
    conversion_rate: number | null
    hot_leads: number
    unassigned: number
  }
  today: {
    new_leads: number
    follow_ups_today: number
    follow_ups_overdue: number
    appointments: number
    awaiting_first_contact: number
    first_contact_target_minutes: number
  }
  charts: {
    by_platform: ChartPoint[]
    by_status: ChartPoint[]
    by_campaign: ChartPoint[]
    trend: ChartPoint[]
  }
  funnel: Array<{ key: string; count: number; of_total: number; from_previous: number }>
  quality: Array<{ key: string; count: number; share: number }>
  response_time: {
    buckets: Array<{ key: string; count: number; share: number }>
    contacted: number
    uncontacted: number
    average_seconds: number | null
    median_seconds: number | null
  }
  /** Absent when no date range is set — "everything" has no previous period. */
  comparison: {
    from: string
    to: string
    total: number
    qualified: number
    hot: number
    appointments: number
    won: number
  } | null
  hot_leads: LeadListItem[]
  overdue_leads: LeadListItem[]
  awaiting_contact_leads: LeadListItem[]
  filters: { projects: Ref[]; users: Ref[] }
}

export interface ReportRow {
  key: string
  label: string
  total: number
  share: number
  qualified: number
  appointments: number
  won: number
  lost: number
  /** Null when there is nothing to divide: a dash, never 0%. */
  conversion_rate: number | null
}

export interface Integration {
  id: string
  provider: string
  name: string | null
  status: 'connected' | 'not_connected' | 'configuration_required' | 'error'
  is_active: boolean
  config: Record<string, unknown> | null
  field_mapping: Record<string, string> | null
  defaults: Record<string, string> | null
  configured_credentials: string[]
  last_synced_at: string | null
  last_error: string | null
  leads_received: number
  webhook_endpoints?: WebhookEndpoint[]
  created_at: string
}

export interface WebhookEndpoint {
  id: string
  key: string
  label: string | null
  url: string
  is_active: boolean
  last_received_at: string | null
  received_count: number
}

export interface IntegrationCard {
  provider: string
  required_credentials: string[]
  /** Connected by approving on the platform: a workspace types no keys for it. */
  approval_only?: boolean
  /** Where that platform's app stands in the owner's console; null where there is no app to wait for. */
  app_state?: 'missing' | 'awaiting_review' | 'ready' | 'per_workspace' | null
  /** Names of what this source still lacks (admin only; absent for others). Never a value. */
  missing?: string[]
  /** Polled by us, rather than calling our webhook. */
  pulls_leads: boolean
  status: Integration['status']
  /** Whether anything really arrived or was read: a connection without it is not shown as working. Null without a connection. */
  evidence?: 'received' | 'none' | null
  integration: Integration | null
}

/** What one poll of a source actually did. */
export interface SyncResult {
  fetched: number
  created: number
  duplicates: number
  skipped: number
  rejected: number
  failed: number
  error: string | null
}

export interface TenantSummary {
  id: string
  name: string
  slug: string
  system_name: string | null
  logo_url: string | null
  primary_color: string | null
  plan: string
  subscription_status: string
  trial_ends_at: string | null
  subscription_ends_at: string | null
  is_active: boolean
  users_count: number | null
  leads_count: number | null
  /** Inbound over the last 30 days — size tells you nothing about activity. */
  leads_last_30_days: number | null
  last_lead_at: string | null
  created_at: string
  plan_name?: string | null
  /** The effective lifecycle state (a lapsed trial reads `trial_expired`). */
  state?: string
  seats_used?: number
  seat_limit?: number | null
  owner?: { id: string; name: string; email: string } | null
}

export interface AppNotification {
  id: string
  type: string
  data: Record<string, unknown> & { title?: string; body?: string; lead_id?: string; link?: string; kind?: string; severity?: 'critical' | 'warning' }
  category?: string | null
  read_at: string | null
  created_at: string
}

export interface TenantSettings {
  locale: 'ar' | 'en'
  currency: string
  timezone: string
  default_country_code: string
  assignment_mode: 'manual' | 'round_robin'
  assignment_strategy?: 'workload' | 'round_robin' | 'performance'
  score_warm_threshold: number
  score_hot_threshold: number
  /** First-contact targets by source and for priority leads; the strictest that applies wins. */
  stage_labels?: Record<string, string>
  sla_rules?: { by_source: Record<string, number>; priority_minutes: number | null }
  first_contact_target_minutes: number
  /** Hours of quiet after which WhatsApp or email replies count as silent; null = measured from the channel's own rate. */
  whatsapp_silent_after_hours?: number | null
  email_silent_after_hours?: number | null
  whatsapp_template: string | null
  /**
   * When the business is open, in its own timezone. Null means always, which
   * is what the response-time clock assumed before anybody could say otherwise.
   * Days are ISO weekday numbers — 7 is Sunday.
   */
  work_days: number[] | null
  work_starts_at: string | null
  work_ends_at: string | null
  quiet_hours_enabled: boolean
  quiet_hours_start: string
  quiet_hours_end: string
  max_contacts_per_day: number
  contact_cooldown_minutes: number
  /** Raw: blank means "the product's default". The value in force is `thresholds`. */
  score_priority_threshold: number | null
  high_value_from: number | null
  stalled_after_days: number | null
  stalled_stage_factor: number | null
  sla_hot_minutes: number | null
  sla_interested_minutes: number | null
  sla_visit_minutes: number | null
  sla_reservation_minutes: number | null
}

export interface LostReason {
  id: string
  label: string
  is_active: boolean
}

export interface CustomField {
  id: string
  key: string
  label: string
  type: 'text' | 'number' | 'select' | 'date' | 'boolean'
  options: string[] | null
  is_required: boolean
  is_active: boolean
}

/** What the settings screen may know about the workspace's mail server — never the password. */
export interface EmailSettings {
  configured: boolean
  /** Where a message would actually go: its own server, ours, or nowhere (log). */
  mode: 'smtp' | 'platform' | 'mock' | 'gmail' | 'outlook'
  host: string | null
  port: number | null
  username: string | null
  encryption: 'tls' | 'ssl'
  from_address: string | null
  from_name: string | null
  has_password: boolean
  mailbox_ready?: boolean
  status: string
  last_error: string | null
}


/** A call made from the lead screen, newest first. */
export interface LeadCall {
  id: string
  direction: string
  status: 'initiated' | 'ringing' | 'answered' | 'completed' | 'failed' | 'no_answer'
  outcome: string | null
  duration_seconds: number | null
  by: string | null
  at: string | null
}

export interface LeadAppointment {
  id: string
  scheduled_at: string | null
  duration_minutes: number
  status: 'requested' | 'confirmed' | 'rescheduled' | 'completed' | 'cancelled' | 'no_show'
  outcome?: 'interested' | 'follow_up' | 'reservation' | 'lost' | null
  location: string | null
  notes: string | null
  outcome_note: string | null
  is_past: boolean
  assignee?: { id: string; name: string } | null
}

export interface NextAction {
  action: string
  urgency: 'critical' | 'high' | 'medium' | 'low'
  reason: string
}

/** A paid capability a plan or an add-on switches on. The server refuses the routes of one that is off. */
export type Feature =
  | 'tracking_hub' | 'advanced_forms' | 'automations' | 'attribution' | 'exports'
  | 'api' | 'advanced_reports' | 'whatsapp' | 'custom_branding' | 'multiple_projects'

export interface UsageMeter {
  used: number
  limit: number | null
  alert: boolean
  over: boolean
}

/** The workspace's subscription, as sent with the session. The server enforces the same facts on its own. */
export interface Subscription {
  plan: { key: string; name: string } | null
  status: 'trialing' | 'active' | 'past_due' | 'suspended' | 'cancelled'
  /** The effective state: a trial whose date passed is `trial_expired` though nobody changed its status. */
  state: 'trialing' | 'active' | 'past_due' | 'suspended' | 'cancelled' | 'trial_expired' | 'expired' | 'disabled'
  usable: boolean
  trial_ends_at: string | null
  subscription_ends_at: string | null
  features: Feature[]
  limits: Record<'projects' | 'leads_per_month' | 'storage_mb', number | null>
  seat_limit: number | null
  usage?: Record<'seats' | 'projects' | 'leads_per_month' | 'storage_mb', UsageMeter>
}
