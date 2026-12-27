import { apiDelete, apiDownload, apiGet, apiPatch, apiPost, http } from '@/lib/api'

export const REPORT_TEMPLATES = ['executive', 'executive_management', 'marketing', 'sales', 'client', 'investor', 'real_estate', 'partner', 'management'] as const
export type ReportTemplate = (typeof REPORT_TEMPLATES)[number]

export const REPORT_SECTIONS = [
  'kpi_volume', 'kpi_cost', 'kpi_revenue', 'funnel', 'interested', 'qualification', 'visits', 'reservations', 'trend',
  'platforms', 'campaigns', 'attribution', 'team', 'sources', 'automation', 'tracking_health', 'insights', 'recommendations', 'statement',
  'exec_marketing', 'exec_sales', 'exec_automation', 'exec_tracking', 'comparison',
  'sales_intel', 'sales_breakdown', 'loss_reasons', 'automation_share',
  'quality', 'marketing_sales', 'decision_metrics', 'real_estate', 'content', 'site', 'sales_funnel', 'ads', 'forms', 'ad_comparison', 'breakdown',
] as const
export type ReportSection = (typeof REPORT_SECTIONS)[number]

/** The sections that show money: the ones to be careful about handing to a client or a broker. */
export const MONEY_SECTIONS: ReportSection[] = ['kpi_cost', 'kpi_revenue', 'exec_marketing', 'exec_sales']

/** The reports a workspace starts from, ready-made. */
export const REPORT_PRESETS = ['executive_management', 'marketing', 'sales', 'client', 'investor', 'real_estate', 'partner'] as const
export type ReportPresetKey = (typeof REPORT_PRESETS)[number]

export interface ReportPreset {
  key: ReportPresetKey
  template: ReportTemplate
  days: number
  compare: boolean
  refresh_seconds: number
  audience: string
  /** A partner report is about one partner. */
  needs_partner: boolean
  sections: Record<ReportSection, boolean>
  layout: LayoutItem[]
}

/** How a report sends itself, at a glance; the schedules are managed on their own. */
export interface ScheduleSummary { id: string; frequency: 'daily' | 'weekly' | 'monthly'; enabled: boolean; next_run_at: string | null; recipients: number }

export type ShareStatus = 'active' | 'paused' | 'archived' | 'expired' | 'revoked'

/** Who sees a section: anyone with the link, or only the team (in the preview, never on the shared page). */
export type SectionVisibility = 'public' | 'team'

/** One line of a report's layout: the order is the array's, and each line says what it shows and to whom. */
export interface LayoutItem {
  key: ReportSection
  on: boolean
  visible_to: SectionVisibility
  /** A period of its own for this section; null follows the report. */
  days: number | null
  /** The figures this component carries; absent means all of them. */
  options?: { metrics?: string[]; /** The sources this component alone is narrowed to; absent means the report's own. */ platforms?: string[] }
}

/** One entry of the server's component registry: what a section is and which figures can be chosen. */
export interface ReportComponent {
  key: ReportSection
  type: 'section' | 'card' | 'chart' | 'table' | 'funnel'
  money: boolean
  metrics: string[]
  money_metrics: string[]
  /** False for a section built from an engine that cannot be cut by platform. */
  by_platform?: boolean
}

export interface ReportLayoutTemplate { id: string; name: string; layout: LayoutItem[]; compare: boolean; days: number }

export interface ReportFilters { from?: string; to?: string; platforms?: string[]; /** The breakdown section's dimension: a fixed column, the budget bands or `cf:<field>`. */ dimension?: string }

export interface ReportShare {
  id: string
  name: string
  template: ReportTemplate
  sections: Record<ReportSection, boolean>
  /** Every section in the order it is shown, with whether it is on and who sees it. */
  layout: LayoutItem[]
  /** Put the previous period beside every figure. */
  compare: boolean
  /** How often an open page refreshes itself, in seconds. */
  refresh_seconds: number
  /** How it opens for a reader. */
  default_view?: 'page' | 'slides'
  allow_download?: boolean
  days: number
  filters?: ReportFilters | null
  project: { id: string; name: string } | null
  /** For a partner's report: whose leads it is, and whether they may see revenue. */
  partner?: { id: string; name: string; show_revenue: boolean } | null
  url: string
  status: ShareStatus
  kind?: 'live' | 'snapshot'
  snapshot?: { generated_at: string; days: number; project: string | null; generated_by: string } | null
  has_password: boolean
  expires_at: string | null
  revoked_at: string | null
  view_count: number
  last_viewed_at: string | null
  created_at: string
  schedules?: ScheduleSummary[]
}

export interface ShareDirectory {
  shares: ReportShare[]
  templates: { key: ReportTemplate; sections: Record<ReportSection, boolean>; layout: LayoutItem[] }[]
  sections: ReportSection[]
  money: ReportSection[]
  /** Every section with its type and the figures it can carry; the settings screen draws itself from this. */
  components?: ReportComponent[]
  presets: ReportPreset[]
  /** The sections this person may not put in a report: they cannot see what they are built from. */
  unavailable: ReportSection[]
}

export function fetchShares() {
  return apiGet<ShareDirectory>('/report-shares')
}

export interface ShareInput {
  name: string
  preset?: ReportPresetKey
  /** A preset brings its own. */
  template?: ReportTemplate
  sections?: Partial<Record<ReportSection, boolean>>
  layout?: LayoutItem[]
  compare?: boolean
  refresh_seconds?: number
  default_view?: 'page' | 'slides'
  allow_download?: boolean
  days?: number
  filters?: ReportFilters | null
  project_id?: string | null
  partner_id?: string | null
  password?: string | null
  expires_at?: string | null
}

/** The report as it would be if the form were saved now: built by the server for the team, stored nowhere. */
export function fetchDraft(payload: ShareInput) {
  return apiPost<SharedReportData & { workspace?: SharedReportData['workspace']; withheld?: string[] }>('/report-shares/draft', payload)
}

export const fetchLayouts = () => apiGet<{ layouts: ReportLayoutTemplate[] }>('/report-layouts')
export const saveLayout = (payload: { name: string; layout: LayoutItem[]; compare: boolean; days: number }) => apiPost<{ layout: ReportLayoutTemplate }>('/report-layouts', payload)
export const renameLayout = (id: string, name: string) => apiPatch<{ layout: ReportLayoutTemplate }>(`/report-layouts/${id}`, { name })
export const duplicateLayout = (id: string) => apiPost<{ layout: ReportLayoutTemplate }>(`/report-layouts/${id}/duplicate`)
/** The report as a spreadsheet: exactly what its preview shows this person. */
export const exportShare = (id: string, format: 'csv' | 'xlsx', filename: string) => apiDownload(`/report-shares/${id}/export`, { format }, `${filename}.${format}`)
export const deleteLayout = (id: string) => apiDelete<{ deleted: boolean }>(`/report-layouts/${id}`)

export function createShare(payload: ShareInput) {
  return apiPost<{ share: ReportShare }>('/report-shares', payload)
}

export function updateShare(id: string, payload: Partial<ShareInput>) {
  return apiPatch<{ share: ReportShare }>(`/report-shares/${id}`, payload)
}

export const shareAction = (id: string, action: 'pause' | 'resume' | 'archive' | 'duplicate' | 'snapshot') => apiPost<{ share: ReportShare }>(`/report-shares/${id}/${action}`)

export function revokeShare(id: string) {
  return apiPost<{ share: ReportShare }>(`/report-shares/${id}/revoke`)
}

export function regenerateShare(id: string) {
  return apiPost<{ share: ReportShare }>(`/report-shares/${id}/regenerate`)
}

export function deleteShare(id: string) {
  return apiDelete<{ deleted: boolean }>(`/report-shares/${id}`)
}

export interface ShareAnalytics {
  total: number
  unique: number
  last_viewed_at: string | null
  daily: { date: string; views: number }[]
  recent: { at: string; device: string }[]
}

export function fetchShareAnalytics(id: string) {
  return apiGet<ShareAnalytics>(`/report-shares/${id}/analytics`)
}

/** What a finding says, as a catalogue key and the numbers to put in it — the page words it in the reader's language. */
export interface Finding {
  key: string
  severity?: 'info' | 'warning' | 'critical'
  values: Record<string, string | number | null>
  /** Where in the product the person goes to act on it; absent on a public link. */
  link?: string | null
}

/** One page of the management report. */
export interface ExecPage<K extends string> {
  figures: Record<K, number | null>
  previous: Partial<Record<K, number | null>> | null
}

/** The sales-intelligence figures. Cost and revenue ones are simply absent when the viewer may not have them. */
export type IntelKey = 'leads' | 'qualified' | 'opportunities' | 'won' | 'quality' | 'qualification_rate' | 'conversion_rate' | 'response_minutes' | 'cycle_days' | 'cpl' | 'cost_per_opportunity' | 'revenue' | 'avg_deal'
export type IntelFigures = Partial<Record<IntelKey, number | null>>
export interface IntelRow extends IntelFigures { key: string | null; label: string | null; platform?: string | null }
export type IntelDimension = 'platform' | 'campaign' | 'rep'

/** Leads (people), events (what automation did) and tasks (follow-ups waiting on a person): three units, never added together. */
export interface AutomationShareData {
  share?: number | null
  events?: { automated: number; human: number; failed: number; waiting_for_person: number }
  leads?: { worked: number; handed_to_person: number }
  tasks?: { open: number; overdue: number }
  takeover_rate?: number | null
  /** An estimate: the actions carried out, each weighted by the minutes a person would have spent (`assumption`). */
  estimated_minutes?: number | null
  estimated_actions?: number
  estimate?: boolean
  assumption?: Record<string, number>
}

/** One figure of the chain; money figures are absent when the viewer may not see them, and null when nobody measured them. */
export interface ChainFigures {
  leads?: number; valid?: number; contactable?: number; engaged?: number; qualified?: number; interested?: number; visits?: number; reservations?: number; appointments?: number; won?: number
  spend?: number | null; revenue?: number | null; cpl?: number | null; cpql?: number | null; cac?: number | null; roas?: number | null
  qualified_rate?: number | null; won_rate?: number | null; revenue_per_lead?: number | null
  /** What reaching each stage cost; null where nothing was spent or nobody got there. */
  cost_per_stage?: Record<string, number | null> | null
}
export interface ChainRow extends ChainFigures {
  key: string
  label?: string | null
  name?: string | null
  platform?: string | null
  index?: number | null
  valid_rate?: number | null; contactable_rate?: number | null; engaged_rate?: number | null; appointment_rate?: number | null
}
export type QualityLevel = 'source' | 'platform' | 'campaign' | 'ad_set' | 'ad' | 'creative'
export type MarketingGroup = 'platform' | 'project' | 'company'
export interface SourceRow { source: string; family?: string; values?: string[]; leads: number; qualified: number; interested: number; visit: number; reservation: number; won: number; revenue?: number; lost?: number; lost_reasons?: { key: string; label: string | null; count: number }[] }
export type KpiKey = 'leads' | 'interested' | 'visits' | 'reservations' | 'won' | 'spend' | 'cpl' | 'cac' | 'roas' | 'revenue'

/** What a shared link shows. Only the sections that are on are present, in the order the owner chose. */
export interface SharedReportData {
  report: { name: string; template: ReportTemplate; days: number; from: string; to: string; generated_at: string; currency: string; compare: boolean; refresh_seconds: number; default_view?: 'page' | 'slides'; allow_download?: boolean; platform_options?: string[]; platform_picked?: string[]; period_options?: number[]; period_picked?: number; fixed?: boolean; previous?: { from: string; to: string } }
  sections: ReportSection[]
  /** Present only on a frozen snapshot: when it was taken. Its numbers, period and filters never change. */
  snapshot?: Record<string, unknown> | null
  workspace: { name: string | null; color: string | null; logo_url: string | null }
  kpis?: Partial<Record<KpiKey, number | null>>
  /** The period-against-period board: each figure this report may show, with the raw value a period earlier (null when there was none). */
  comparison?: { key: KpiKey; current: number | null; previous: number | null }[]
  /** The same figures a period earlier, when the report compares. */
  previous?: Partial<Record<KpiKey, number | null>>
  interested?: { levels: { key: 'hot' | 'interested' | 'visit_ready' | 'reservation_ready'; count: number }[]; total: number; late: number; on_time_pct: number | null }
  qualification?: { qualified: number; partial: number; unqualified: number; total: number; rate: number | null }
  visits?: { booked: number; completed: number; no_show: number; cancelled: number; completion_rate: number | null; by_day?: { date: string; count: number }[] }
  reservations?: { pending: number; confirmed: number; converted: number; cancelled: number; conversion_rate: number | null }
  automation?: { handled_pct: number | null; automated: number; human: number; needs_human: number }
  /** The management report's four pages: each a group of figures, with the period before beside it when the report compares. */
  exec_marketing?: ExecPage<'spend' | 'leads' | 'cpl' | 'qualified' | 'cpql' | 'interested' | 'visits' | 'reservations' | 'cac' | 'roas'>
  exec_sales?: ExecPage<'assigned' | 'contacted' | 'response_minutes' | 'follow_up_completion' | 'visits' | 'reservations' | 'won' | 'revenue' | 'close_rate' | 'sla'>
  exec_automation?: ExecPage<'coverage' | 'success' | 'failures' | 'needs_human'>
  exec_tracking?: ExecPage<'attribution' | 'utm_health' | 'unattributed' | 'offline_sent' | 'offline_failed' | 'offline_success'>
  tracking_health?: { platform: string; state: string; sent: number; failed: number; last_sent_at: string | null }[]
  attribution?: { models: Record<'first' | 'last' | 'linear' | 'position', { key: string; label: string | null; leads: number; interested: number; visits: number; reservations: number; won: number; revenue?: number }[]> }
  insights?: Finding[]
  recommendations?: Finding[]
  /** A partner's own statement: terms, what they brought, what they are owed and have been paid. */
  statement?: {
    partner: string
    terms: { type: 'percentage' | 'fixed'; percent: number | null; fixed: number | null; agreed: boolean }
    funnel: { leads: number; qualified: number; visits: number; reservations: number; won: number }
    commission: { due: number | null; paid: number; balance: number | null }
    deals: { won_at: string | null; commission: number | null; value?: number }[]
    payments: { paid_on: string; amount: number; reference: string | null }[]
    revenue?: number
  }
  /** The period before, day by day, when the report compares. */
  previous_trend?: { date: string; leads: number; interested: number; visits: number; reservations: number; won: number; spend?: number; revenue?: number }[]
  funnel?: { key: 'leads' | 'qualified' | 'interested' | 'visits' | 'reservations' | 'won'; count: number; rate: number | null; lost: number | null; cost?: number | null; definition?: string; href?: string; /** The step a period earlier; present only when the report compares, null when that period had no leads. */ previous?: number | null }[]
  trend?: { date: string; leads: number; interested: number; visits: number; reservations: number; won: number; spend?: number; revenue?: number }[]
  platforms?: { previous?: Record<string, number | null>; key: string; leads: number; qualified?: number; interested?: number; visits?: number; reservations?: number; won?: number; spend?: number; revenue?: number }[]
  campaigns?: { previous?: Record<string, number | null>; name: string; platform: string; leads: number; qualified: number; interested: number; visits: number; reservations: number; won: number; spend?: number | null; cpl?: number | null; cac?: number | null; roas?: number | null; revenue?: number }[]
  team?: { previous?: Record<string, number | null>; name: string; leads: number; contacted: number; interested: number; visits: number; reservations: number; won: number; response_minutes: number | null }[]
  decision_metrics?: import('./decision').DecisionCohort
  breakdown?: { dimension: string; total: number; previous_total?: number; rows: import('./breakdown').BreakdownRow[] }
  content?: { previous?: Record<string, number | null>; name: string; platform: string | null; leads: number; qualified: number; won: number; ctr: number | null; fatigue: number | null; spend?: number | null; cpql?: number | null }[]
  ads?: { name: string; platform: string; leads: number; qualified: number; won: number; spend?: number | null; cpl?: number | null }[]
  forms?: { name: string; leads: number; qualified: number; won: number }[]
  ad_comparison?: Record<string, string | number | null>[]
  site?: { previous?: Record<string, number | null>; name: string; channel: string; clicks: number; visitors: number; leads: number; qualified: number; won: number }[]
  sales_intel?: { figures: IntelFigures; previous: IntelFigures | null }
  sales_breakdown?: Record<IntelDimension, IntelRow[]>
  loss_reasons?: { total: number; rows: { key: string; label: string | null; count?: number; share?: number | null }[] }
  sales_funnel?: { stages: NonNullable<SharedReportData['funnel']>; losses: SharedReportData['loss_reasons'] | null }
  automation_share?: AutomationShareData
  sources?: { previous?: Record<string, number | null>; platform: string; leads: number; contacted: number; qualified: number; won: number; score: number | null; response_minutes: number | null }[]
  /** Lead quality along the whole chain at one level, counted through the funnel's own conditions. */
  quality?: { level: QualityLevel; rows: ChainRow[]; totals: ChainFigures; previous_totals: ChainFigures | null }
  real_estate?: RealEstateReportData
  /** Marketing against sales: synced campaigns grouped, and every lead by the platform it came from. */
  marketing_sales?: {
    group: MarketingGroup
    basis: { synced_campaigns: number; campaign_basis_available: boolean; by_person: boolean }
    rows: ChainRow[]
    totals: ChainFigures | null
    previous_totals: ChainFigures | null
    sources: { rows: SourceRow[]; totals: Partial<Record<'leads' | 'qualified' | 'interested' | 'visit' | 'reservation' | 'won' | 'revenue', number>>; previous_totals: Partial<Record<string, number>> | null }
  }
}

/** The real-estate sales report. A block the viewer may not see is absent or null, never zero. */
export interface RealEstateReportData {
  /** The funnel a period earlier: present only when the report compares, null when that period had no leads. */
  previous?: { funnel: Record<string, number>; rates: Record<string, number | null> } | null
  funnel: Record<string, number>
  rates: Record<string, number | null>
  costs: Record<string, { value: number | null; reason: 'no_spend' | 'no_events' | null }> | null
  sources: { key: string; label?: string; leads: number }[]
  projects: { name: string | null; leads: number; qualified: number; visits_booked: number; visits_done: number; reservations: number; sales: number; reserved_value?: number | null; revenue?: number | null }[]
  unit_types: { unit_type: string; leads: number; qualified: number; visits_done: number; reservations: number; sales: number }[]
  stage_days: { stage: string; median_days: number; n: number }[]
  stalled: { stage: string; open: number; stalled: number }[]
  losses: { total: number; rows: { key: string; label: string | null; count: number; share: number | null }[] }
  money: { reservations: { open: number; converted: number; lapsed: number }; reserved_value?: number | null; sales: number; revenue?: number | null; unpriced_sales?: number }
  confirmed?: { cost?: ConfirmedFigure; revenue?: ConfirmedFigure }
  stall_days: number
}

/** What a person confirmed in the period: absent entries are a null total with a reason, never zero. */
export interface ConfirmedFigure { entries: number; total: number | null; reason: 'no_entries' | null; per?: Record<string, number | null> | null }

export const fetchRealEstateReport = (params: Record<string, unknown>) => apiGet<{ report: { from: string; to: string; currency: string; costs: boolean; earnings: boolean }; real_estate: RealEstateReportData }>('/reports/real-estate', params)

export type SharedReportResult =
  | { kind: 'ok'; data: SharedReportData }
  | { kind: 'password'; name: string | null; workspace: { name: string | null; color: string | null } }
  | { kind: 'expired' }
  | { kind: 'gone' }

/**
 * Opens a shared report. Public — no session — so it asks the server directly and reads the
 * status itself: "a password is needed" and "this ended" are screens, not errors.
 */
export async function fetchSharedReport(token: string, password?: string, refresh = false, platform = '', days = 0): Promise<SharedReportResult> {
  const response = await http.get(`/shared/reports/${token}`, {
    // A reader narrowing to a platform: the server does the narrowing and only within what the owner allows.
    params: platform || days ? { ...(platform ? { platforms: platform } : {}), ...(days ? { days } : {}) } : undefined,
    // An open page asking again is the same view, not another one.
    headers: { ...(password ? { 'X-Share-Password': password } : {}), ...(refresh ? { 'X-Share-Refresh': '1' } : {}) },
    validateStatus: () => true,
  })

  if (response.status === 200) return { kind: 'ok', data: response.data.data as SharedReportData }
  if (response.status === 401) return { kind: 'password', name: response.data?.data?.name ?? null, workspace: response.data?.data?.workspace ?? { name: null, color: null } }
  if (response.status === 410) return { kind: 'expired' }

  return { kind: 'gone' }
}

/** The report as a file, for a reader of the link. The owner has to have allowed it; the server refuses otherwise. */
export async function downloadSharedReport(token: string, format: 'csv' | 'xlsx', password?: string, platform = '', days = 0): Promise<boolean> {
  const response = await http.get(`/shared/reports/${token}/export`, {
    params: { format, ...(platform ? { platforms: platform } : {}), ...(days ? { days } : {}) },
    headers: password ? { 'X-Share-Password': password } : {},
    responseType: 'blob',
    validateStatus: () => true,
  })
  if (response.status !== 200) return false

  const href = URL.createObjectURL(response.data as Blob)
  const link = document.createElement('a')
  link.href = href
  link.download = `report.${format}`
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(href)

  return true
}

/** The report as the team sees it, including the sections kept for the team. */
export function fetchSharePreview(id: string) {
  return apiGet<SharedReportData & { workspace?: SharedReportData['workspace'] }>(`/report-shares/${id}/preview`)
}

export interface SalesIntelParams { from?: string; to?: string; days?: number; project_id?: string; source?: string; owner_id?: string }

/** Sales intelligence on the analytics screen: the sections a report carries, under the screen's filters. */
export interface SalesIntelligenceData extends Pick<SharedReportData, 'sales_intel' | 'sales_breakdown' | 'loss_reasons' | 'automation_share'> {
  report: { from: string; to: string; currency: string; compare: boolean; previous: { from: string; to: string } | null; costs: boolean; earnings: boolean }
}

export const fetchSalesIntelligence = (params: SalesIntelParams) => apiGet<SalesIntelligenceData>('/reports/sales-intelligence', params as Record<string, unknown>)
