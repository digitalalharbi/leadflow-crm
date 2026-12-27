import { apiDelete, apiGet, apiPatch, apiPost } from '@/lib/api'

export const CHANNELS = ['meta', 'tiktok', 'snapchat', 'google', 'x', 'linkedin', 'whatsapp', 'landing_page', 'portal', 'email', 'sms', 'influencer', 'broker', 'qr', 'other'] as const
export type Channel = (typeof CHANNELS)[number]

export interface LinkStats {
  clicks: number
  visitors: number
  visits: number
  forms: number
  whatsapp_clicks: number
  call_clicks: number
  leads: number
  qualified: number
  won: number
  revenue: number
  conversion: number | null
  last_event_at: string | null
  /** Of the people this link brought: how many were interested, saw a unit, held one. Absent on an older server. */
  interested?: number
  visits_done?: number
  reservations?: number
  /** Counted taps by device, and where they came from (the page the tap happened on; "direct" means not known). Absent on an older server. */
  devices?: Record<'mobile' | 'desktop' | 'tablet' | 'unknown', number>
  sources?: { source: string; count: number }[]
  /** Hits seen and NOT counted, by reason: bot, prefetch, preview, repeat. */
  filtered?: Record<string, number>
}

export const DESTINATION_TYPES = ['whatsapp', 'landing_page', 'form', 'web'] as const
export type DestinationType = (typeof DESTINATION_TYPES)[number]

/** What the marketer declared the link is for. A declaration — never a verification. */
export interface LinkSource {
  kind: 'declared'
  platform?: string
  account?: string
  campaign?: string
  adset?: string
  ad?: string
  declared_at?: string
}

export interface TrackingLink {
  id: string
  token: string
  url: string
  name: string
  kind: 'link' | 'qr'
  channel: Channel
  project?: { id: string; name: string } | null
  property?: { id: string; code: string } | null
  campaign?: { id: string; name: string } | null
  ad?: { id: string; name: string } | null
  creative?: { id: string; name: string } | null
  rep?: { id: string; name: string } | null
  partner?: { id: string; name: string; type: string } | null
  /** What a QR code is printed on. */
  placement?: Placement | null
  landing_page: string | null
  branch: string | null
  destination_url: string | null
  utm: Partial<Record<'source' | 'medium' | 'campaign' | 'term' | 'content', string>>
  /** `redirect` sends the visitor on; `landing` opens a page of ours, with the form. */
  mode?: 'redirect' | 'landing'
  landing_form?: { id: string; name: string; status: string } | null
  landing_url?: string | null
  custom_params?: Record<string, string>
  is_active: boolean
  is_live: boolean
  expires_at: string | null
  stats: LinkStats
  destination_type?: DestinationType | null
  destination_host?: string | null
  link_source?: LinkSource | null
  provider_campaign_matched?: boolean
  whatsapp?: { number: string; text: string | null; ref: string } | null
  revision?: number
}

export const PLACEMENTS = ['project', 'property', 'event', 'billboard', 'rep', 'broker', 'other'] as const
export type Placement = (typeof PLACEMENTS)[number]

export interface LinkInput {
  name: string
  kind?: 'link' | 'qr'
  channel?: Channel
  partner_id?: string | null
  placement?: Placement | null
  project_id?: string | null
  campaign_id?: string | null
  destination_url?: string | null
  destination_type?: DestinationType
  whatsapp_number?: string | null
  whatsapp_text?: string | null
  link_source?: Partial<Omit<LinkSource, 'kind' | 'declared_at'>> | null
  reason?: string | null
  landing_page?: string | null
  branch?: string | null
  utm_source?: string | null
  utm_medium?: string | null
  utm_campaign?: string | null
  utm_term?: string | null
  utm_content?: string | null
  mode?: 'redirect' | 'landing'
  landing_form_id?: string | null
  property_id?: string | null
  ad_id?: string | null
  creative_id?: string | null
  user_id?: string | null
  custom_params?: Record<string, string> | null
  is_active?: boolean
}

export interface LinkDetail {
  link: TrackingLink
  recent: { type: string; at: string; device: string | null; browser: string | null; referrer: string | null; lead_id: string | null }[]
  embed: { link: string; script: string }
}

export const MODELS = ['first', 'last', 'linear', 'position'] as const
export type AttributionModel = (typeof MODELS)[number]
export const DIMENSIONS = ['channel', 'link', 'campaign', 'ad', 'creative', 'project', 'rep', 'partner', 'landing_page', 'branch', 'source'] as const
export type Dimension = (typeof DIMENSIONS)[number]

export interface AttributionRow {
  key: string
  label: string | null
  clicks: number
  leads: number
  qualified: number
  interested: number
  appointments: number
  visits: number
  reservations: number
  won: number
  revenue: number
  conversion: number | null
}

export interface AttributionData {
  model: AttributionModel
  dimension: Dimension
  from: string
  to: string
  days: number
  totals: { leads: number; unattributed: number; unattributed_percent: number | null; qualified: number; interested: number; appointments: number; visits: number; reservations: number; won: number; revenue: number }
  rows: AttributionRow[]
}

/** One campaign's links side by side. `ahead` is named only when two links each have enough clicks to compare. */
export interface CampaignBoardRow {
  campaign: { id: string; name: string } | null
  links: number
  live: number
  clicks: number
  leads: number
  conversion: number | null
  ahead: string | null
  link_ids: string[]
}

export const fetchLinks = (days?: number) => apiGet<{ links: TrackingLink[]; campaigns?: CampaignBoardRow[] }>('/tracking/links', days ? { days } : undefined)
export const fetchLink = (id: string) => apiGet<LinkDetail>(`/tracking/links/${id}`)
export const createLink = (input: LinkInput) => apiPost<{ link: TrackingLink }>('/tracking/links', input)
export const updateLink = (id: string, input: Partial<LinkInput>) => apiPatch<{ link: TrackingLink }>(`/tracking/links/${id}`, input)
export const deleteLink = (id: string) => apiDelete(`/tracking/links/${id}`)
/** The slice of leads the credit question is asked of. Every key is optional; together they narrow. */
export interface AttributionFilters {
  project_id?: string
  campaign_id?: string
  platform?: string
  ad_id?: string
  creative_id?: string
  partner_id?: string
  rep_id?: string
}

export const fetchAttribution = (model: AttributionModel, dimension: Dimension, days: number, filters: AttributionFilters = {}) =>
  apiGet<AttributionData>('/tracking/attribution', { model, dimension, days, ...clean(filters) })

const clean = (filters: AttributionFilters) => Object.fromEntries(Object.entries(filters).filter(([, v]) => v)) as Record<string, string>

export const COMPARE_METRICS = ['revenue', 'interested', 'visits', 'reservations'] as const
export type CompareMetric = (typeof COMPARE_METRICS)[number]

export interface AttributionCompare {
  dimension: Dimension
  models: AttributionModel[]
  rows: {
    key: string
    label: string | null
    by_model: Record<AttributionModel, { leads: number; interested: number; visits: number; reservations: number; won: number; revenue: number }>
    /** How far apart the models are on this bucket, in percent of the largest figure: an argument, not a fact. */
    swing: { reservations: number; revenue: number }
  }[]
  totals: Record<AttributionModel, { leads: number; interested: number; visits: number; reservations: number; won: number; revenue: number }>
  unattributed_percent: number | null
}

export const fetchAttributionCompare = (dimension: Dimension, days: number, filters: AttributionFilters = {}) =>
  apiGet<AttributionCompare>('/tracking/attribution/compare', { dimension, days, ...clean(filters) })

export interface AttributionOptions {
  campaigns: { id: string; name: string }[]
  ads: { id: string; name: string }[]
  creatives: { id: string; name: string }[]
  partners: { id: string; name: string }[]
  reps: { id: string; name: string }[]
  platforms: string[]
}

export const fetchAttributionOptions = () => apiGet<AttributionOptions>('/tracking/attribution/options')

export type HealthStatus = 'healthy' | 'attention' | 'risk' | 'idle'

export interface PlatformHealth {
  platform: 'meta' | 'tiktok' | 'snapchat' | 'google_ads' | 'x' | 'linkedin' | 'whatsapp' | 'landing_page'
  status: HealthStatus
  connected: boolean
  receiving: boolean
  events: number
  accepted: number
  last_event_at: string | null
  success_rate: number | null
  rejected: number
  duplicates: number
  duplicate_rate: number | null
  leads: number
  missing_utm: number
  missing_utm_percent: number | null
  unattributed: number
  unattributed_percent: number | null
  origin_action: OriginAction | null
  /** Organic and untraceable leads: how people arrive, never an error. */
  organic_unknown: number
  sync_state: 'error' | 'failing' | null
  offline: {
    state: string
    configured: boolean
    missing: string[]
    sent: number
    failed: number
    last_sent_at: string | null
    last_error: string | null
    won_last_sent_at: string | null
    won_waiting: number
  } | null
  trend: number[]
}

export interface HealthRecommendation {
  key: 'won_not_sent' | 'platform_silent' | 'rejecting' | 'duplicates' | 'paid_unlinked' | 'paid_reconnect' | 'links_without_utm' | 'leads_without_utm' | 'no_links'
  severity: 'critical' | 'warning'
  platform: PlatformHealth['platform'] | null
  params: Record<string, number>
  to: 'health' | 'attribution' | 'links'
}

export interface TrackingHealthData {
  days: number
  summary: { connected: number; receiving: number; at_risk: number; platforms: number; unattributed_percent: number | null; missing_utm_percent: number | null; links_without_utm_percent: number | null }
  platforms: PlatformHealth[]
  recommendations: HealthRecommendation[]
}

export type OriginAction = 'create_link' | 'reconnect'
export type OriginClass = 'tracked' | 'campaign' | 'organic' | 'untraceable' | 'paid_missing'
export type Capability = 'yes' | 'partial' | 'no'

export interface OriginPlatform {
  platform: string
  paid: boolean
  leads: number
  classes: Record<OriginClass, number>
  missing: number
  missing_percent: number | null
  no_utm: number
  action: OriginAction | null
  lacks: string[]
}

export interface OriginsData {
  total: number
  classes: Record<OriginClass, number>
  paid: { leads: number; missing: number; percent: number | null }
  platforms: OriginPlatform[]
  capabilities: Record<string, Record<string, Capability>>
  fields: string[]
}

export const fetchOrigins = (days: number) => apiGet<OriginsData>('/tracking/origins', { days })

export const fetchTrackingHealth = (days: number) => apiGet<TrackingHealthData>('/tracking/health', { days })

/** The link as a QR code (SVG). Fetched with the session, so it is a blob rather than an <img src>. */
export async function fetchLinkQr(id: string): Promise<string> {
  const { http } = await import('@/lib/api')
  const response = await http.get(`/tracking/links/${id}/qr`, { responseType: 'text', transformResponse: (data) => data })

  return response.data as string
}

export type QrFormat = 'svg' | 'png'

/** The code as a file the person saves: fetched with their session, then handed to the browser. */
export async function downloadLinkQr(id: string, format: QrFormat, name: string): Promise<void> {
  const { http } = await import('@/lib/api')
  const response = await http.get(`/tracking/links/${id}/qr`, { params: { format, size: format === 'png' ? 1024 : undefined, download: 1 }, responseType: 'blob' })
  const url = URL.createObjectURL(response.data as Blob)
  const anchor = document.createElement('a')

  anchor.href = url
  anchor.download = `qr-${name.replace(/[^\p{L}\p{N}]+/gu, '-').replace(/^-|-$/g, '') || 'link'}.${format}`
  anchor.click()
  URL.revokeObjectURL(url)
}

export const PRINT_SIZES = ['sticker', 'flyer', 'poster'] as const
export type PrintSize = (typeof PRINT_SIZES)[number]

const PAGE: Record<PrintSize, { page: string; qr: string; title: string }> = {
  sticker: { page: 'A6', qr: '70mm', title: '16pt' },
  flyer: { page: 'A5', qr: '110mm', title: '22pt' },
  poster: { page: 'A4', qr: '150mm', title: '30pt' },
}

const escapeHtml = (text: string) => text.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string)

/** A page ready for the printer: the code at a size that scans from where it hangs, the name, and the short link under it. */
export function printableQr(svg: string, opts: { title: string; subtitle?: string; url: string; size: PrintSize; dir: 'rtl' | 'ltr' }): string {
  const p = PAGE[opts.size]

  return `<!doctype html><html dir="${opts.dir}"><head><meta charset="utf-8"><title>${escapeHtml(opts.title)}</title><style>
@page { size: ${p.page}; margin: 10mm }
html, body { margin: 0; height: 100% }
body { font-family: system-ui, sans-serif; display: grid; place-items: center; text-align: center }
main { display: grid; gap: 6mm; justify-items: center }
h1 { margin: 0; font-size: ${p.title} }
p { margin: 0; color: #444; font-size: 11pt }
.qr svg { width: ${p.qr}; height: ${p.qr} }
.url { direction: ltr; font-family: ui-monospace, monospace; font-size: 10pt }
</style></head><body><main><h1>${escapeHtml(opts.title)}</h1>${opts.subtitle ? `<p>${escapeHtml(opts.subtitle)}</p>` : ''}<div class="qr">${svg}</div><p class="url">${escapeHtml(opts.url)}</p></main></body></html>`
}

export interface LinkRevision {
  id: number
  revision: number
  action: 'created' | 'destination_changed' | 'paused' | 'resumed' | 'source_changed' | 'renamed' | 'updated'
  at: string
  by: string | null
  reason: string | null
  changes: { before?: Record<string, unknown>; after?: Record<string, unknown>; applies_from?: string; affects_attribution?: string[] }
}

export const fetchRevisions = (id: string) => apiGet<{ revisions: LinkRevision[]; revision: number }>(`/tracking/links/${id}/revisions`)

export interface LinkTest { live: boolean; allowed: boolean; type: DestinationType | null; host: string | null; resolved_url: string | null; open_url: string | null }

/** Where the link goes right now and an address that opens it without being counted. Nothing is fetched by the server. */
export const testLink = (id: string) => apiPost<{ test: LinkTest }>(`/tracking/links/${id}/test`, {})

export interface ApprovedHost { id: number; host: string; created_at: string }
export const fetchApprovedHosts = () => apiGet<{ hosts: ApprovedHost[] }>('/tracking/approved-hosts')
export const approveHost = (host: string) => apiPost<{ host: ApprovedHost }>('/tracking/approved-hosts', { host })
export const removeApprovedHost = (id: number) => apiDelete(`/tracking/approved-hosts/${id}`)

export type WhatsappAvailability = 'connected' | 'test' | 'unavailable'
export interface WhatsappMetrics {
  availability: WhatsappAvailability
  link_clicks: number
  estimated_unique_visits: number
  metrics: {
    inbound_messages: number | null
    unique_senders: number | null
    new_conversations: number | null
    accepted_leads: number | null
    human_replies: number | null
    qualified_leads: number | null
    appointments: number | null
    conversations: { verified: number; inferred: number; unattributed: number } | null
  }
}
export interface WhatsappInboundRow { at: string; opens_conversation: boolean; status: 'verified' | 'inferred' | 'unattributed'; basis: string | null; link: { id: string; name: string } | null; is_test: boolean; lead_created: boolean }
export const fetchWhatsappMetrics = (days: number, linkId?: string) => apiGet<WhatsappMetrics>('/tracking/whatsapp/metrics', { days, ...(linkId ? { link_id: linkId } : {}) })
export const fetchWhatsappInbound = () => apiGet<{ messages: WhatsappInboundRow[]; availability: WhatsappAvailability }>('/tracking/whatsapp/inbound')
export const simulateWhatsapp = (body: { link_id?: string; with_reference?: number; without_reference?: number; with_referral?: number }) => apiPost<{ created: number }>('/tracking/whatsapp/simulate', body)
export const clearWhatsappSimulation = () => apiDelete<{ deleted: number }>('/tracking/whatsapp/simulate')

/** The links centre read: this period against the one before, the funnel, what no link can claim, a small trend per link. */
export interface LinkCentreData {
  range: { from: string; to: string; days: number }
  counts: Record<string, number | null>
  previous: Record<string, number | null>
  funnel: { key: string; count: number; drop_off: number | null; of_start: number | null }[]
  trend: { date: string; clicks: number; views: number; submissions: number; leads: number; won: number }[]
  /** Leads in the period that no link claimed: kept apart, never folded into a link. */
  unknown: { leads: number; claimed: number; previous: number; total?: number; sources?: { platform: string; leads: number; has_link: boolean }[] }
  /** By link id: one number per day of the period. */
  sparks: Record<string, { clicks: number[]; leads: number[] }>
  /** Judged by the server over every link of the workspace, never over the page that happened to load. */
  weakest?: { link: WeakLink | null; campaign: WeakCampaign | null }
  /** How many of EVERY link are in each state (the card rules), counted on the server. */
  states?: Record<'paused' | 'expired' | 'quiet' | 'leaky' | 'earning' | 'running' | 'attention', number>
}

export interface WeakLink { id: string; token: string; name: string; channel: string; clicks: number; leads: number; rate: number | null; average: number | null; reason: 'no_leads' | 'below_average' }
export interface WeakCampaign { id: string; name: string; clicks: number; leads: number; rate: number | null; average: number | null; link_ids: string[] }

export const fetchCentre = (days: number, channel?: string) => apiGet<LinkCentreData>('/tracking/centre', { days, ...(channel ? { channel } : {}) })

export interface LinkPreviewCheck {
  ok: boolean
  status: number | null
  final_url: string
  host: string | null
  redirect_to: string | null
  reason: 'invalid' | 'https_only' | 'not_public' | 'unresolved' | 'unreachable' | 'redirects' | 'status' | 'utm_missing' | null
  checks: { https: boolean; public_host: boolean; resolved: boolean; reachable: boolean; utm: boolean }
}
/** Open the final address once before it is saved. Nothing is stored. */
export const previewTestLink = (url: string, params: Record<string, string>) => apiPost<{ check: LinkPreviewCheck }>('/tracking/links/preview-test', { url, params })
export interface EntryLevelsData {
  total: number
  levels: { key: 'qr' | 'link' | 'form' | 'platform' | 'marked' | 'direct' | 'unknown'; href?: string; leads: number; share: number | null }[]
  click_ids: { platform: string; click_id: string; leads: number; with_id: number; rate: number | null }[]
  pages?: { id: string | null; name: string | null; leads: number; utm_rate: number | null; click_id_rate: number | null }[]
  utm: { leads: number; complete: number; rate: number | null }
}
export const fetchEntryLevels = (days: number) => apiGet<EntryLevelsData>('/tracking/entry', { days })

/* ------------------------------------------------------------------ what to add to an ad's link so its campaign, ad set and ad reach the customer */
export interface AdMacroPlatform {
  platform: string
  kind: 'query' | 'api'
  params: string | null
  ad_url: string | null
  fields: Record<string, { param: string; macro: string }>
  /** Fields the platform's documentation does not confirm: left out, never guessed. */
  unconfirmed: string[]
}
export const fetchAdMacros = (uuid: string) => apiGet<{ url: string; platforms: AdMacroPlatform[] }>(`/tracking/links/${uuid}/macros`)
