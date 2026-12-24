import { apiDelete, apiGet, apiPatch, apiPost } from '@/lib/api'

export type SourceType = 'landing_page' | 'platform_form' | 'google_sheet' | 'whatsapp' | 'call' | 'api' | 'import'
export type SourceStatus = 'connected' | 'awaiting_setup' | 'error'

export interface LeadSource {
  id: string
  type: SourceType
  name: string
  status: SourceStatus
  leads: number
  qualified: number
  appointments: number
  sales: number
  conversion_rate: number | null
  last_lead_at: string | null
  tracking_health: 'receiving' | 'quiet' | 'not_applicable'
  state?: string
  path?: string | null
  provider?: string
  clicks?: number
  is_active?: boolean
}

export interface LeadFormMapping {
  id: string
  provider: string
  account_ref: string | null
  form_ref: string
  form_name: string | null
  field_mapping: Record<string, string>
  is_active: boolean
}

export interface PageComparison {
  id: string
  name: string
  status: string
  path: string | null
  views: number
  leads: number
  conversion_rate: number | null
  qualified: number
  appointments: number
  sales: number
  revenue_minor: number
}

export const LEAD_FORM_PROVIDERS = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin'] as const
export const MAPPING_TARGETS = ['full_name', 'phone', 'email', 'city', 'budget_max', 'purchase_purpose', 'payment_method', 'preferred_property_type', 'preferred_location', 'purchase_timeline'] as const

const base = (projectId: string) => `/projects/${projectId}/lead-sources`

export const fetchLeadSources = (projectId: string) => apiGet<{ sources: LeadSource[]; totals: { sources: number; connected: number; leads: number; sales: number } }>(base(projectId))
export const fetchPageComparison = (projectId: string) => apiGet<{ days: number; pages: PageComparison[] }>(`${base(projectId)}/compare`)
export const createLeadFormMapping = (projectId: string, body: { provider: string; form_ref: string; form_name?: string | null; field_mapping?: Record<string, string>; adopt_existing?: boolean }) => apiPost<{ mapping: LeadFormMapping; adopted: number }>(`${base(projectId)}/mappings`, body)
export const updateLeadFormMapping = (projectId: string, id: string, body: Partial<Pick<LeadFormMapping, 'is_active' | 'field_mapping' | 'form_name'>>) => apiPatch<{ mapping: LeadFormMapping }>(`${base(projectId)}/mappings/${id}`, body)
export const deleteLeadFormMapping = (projectId: string, id: string) => apiDelete(`${base(projectId)}/mappings/${id}`)
export const setProjectLogo = (projectId: string, url: string | null) => apiPatch<{ logo_url: string | null }>(`${base(projectId)}/logo`, { url })

export type FormState = 'mapped_here' | 'mapped_elsewhere' | 'unmapped'

/** One form a project can take: listed by the platform, already seen through its leads, or both. */
export interface PlatformFormRow {
  form_ref: string
  form_name: string | null
  account: string | null
  origin: 'approved' | 'seen' | 'both'
  platform_status: string | null
  state: FormState
  mapping_id: string | null
  leads: number
  leads_without_project: number
  last_seen_at: string | null
}

export interface MappingPreview {
  sample_from: 'provided' | 'stored' | 'none'
  project: { id: string; name: string }
  mapped: Array<{ question: string; target: string; filled: boolean | null; value?: string }>
  unmapped_questions: string[]
  suggested_mapping: Record<string, string>
  identity: { phone: boolean; email: boolean }
  /** Null while there is nothing to judge (no sample and no stored leads). */
  accepted: boolean | null
  reason?: 'phone_invalid' | 'no_identity' | null
  consent: { question: string | null; mapped: boolean }
  phone_normalised: string | null
  matches_existing: boolean | null
}

export interface UnmappedForm { provider: string; form_ref: string; form_name: string | null; leads: number; leads_without_project: number; last_seen_at: string | null }

export const fetchPlatformForms = (projectId: string, provider: string) => apiGet<{ supported: boolean; error: string | null; forms: PlatformFormRow[] }>(`${base(projectId)}/forms?provider=${provider}`)
export const previewFormMapping = (projectId: string, body: { provider: string; form_ref: string; field_mapping: Record<string, string>; sample?: Record<string, string> }) => apiPost<MappingPreview>(`${base(projectId)}/mappings/preview`, body)
export const unmappedFormsQuery = { queryKey: ['unmapped-forms'] as const, queryFn: () => apiGet<{ forms: UnmappedForm[]; total: number; leads: number }>('/integrations/unmapped-forms'), staleTime: 30_000 }
