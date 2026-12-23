import { can, useAuth } from '@/stores/auth'
import { useQuery } from '@tanstack/react-query'
import { ApiError, apiDelete, apiGet, apiPatch, apiPost, apiPut } from '@/lib/api'

export interface Company {
  id: string
  name: string
  description: string | null
  color: string | null
  is_active: boolean
  projects_count?: number
  members?: { id: string; name: string }[]
}

export interface CompanyMetrics {
  id: string
  leads: number
  open: number
  hot: number
  won: number
  new_30d: number
  /** Null when the company has no leads: nothing measured, shown as a dash. */
  conversion_rate: number | null
}

export interface CompanyProjectRow {
  id: string
  name: string
  status: string
  location: string | null
  leads: number
  open: number
  hot: number
  won: number
  new_30d: number
  /** Null when the company has no leads: nothing measured, shown as a dash. */
  conversion_rate: number | null
}

export interface CompaniesResponse {
  companies: Company[]
  metrics: CompanyMetrics[]
  /** Whether this person is held to some of the companies. */
  restricted: boolean
}

export const COMPANIES_KEY = ['companies'] as const

export function fetchCompanies(all = false) {
  return apiGet<CompaniesResponse>('/companies', all ? { all: true } : undefined)
}

/** The holding's companies, shared by the switcher, the overview and the form. */
export function useCompanies() {
  // Not asked by a role the permission matrix refuses (marketing got a 403 on every page). The long-standing roles
  // keep reading the companies they belong to — a rep's company label comes from here.
  // A person the matrix decides (a role the workspace built, or one of the specialised roles) is asked only when it grants
  // companies. The three long-standing roles without a built role are not matrix-governed on the server — every sign-in
  // carries their permission list all the same, so its presence says nothing — and always read their own companies.
  const allowed = useAuth((s) => !s.isSuperAdmin && (can.has(s.user, 'companies.view') || (!s.user?.access_role && ['admin', 'manager', 'sales'].includes(s.user?.role ?? ''))))

  return useQuery({
    queryKey: COMPANIES_KEY,
    // A role the workspace has taken companies away from is refused once and then remembered as "none" for the
    // minute: an errored query is asked again on every screen, which was a wasted 403 on every navigation.
    queryFn: () => fetchCompanies().catch((caught: unknown) => {
      if (caught instanceof ApiError && caught.status === 403) return { companies: [], metrics: [], restricted: false }

      throw caught
    }),
    staleTime: 5 * 60_000,
    enabled: allowed,
  })
}

export type CompanyPayload = Partial<Pick<Company, 'name' | 'description' | 'color' | 'is_active'>>

export function createCompany(payload: CompanyPayload) {
  return apiPost<{ company: Company }>('/companies', payload)
}

export function updateCompany(id: string, payload: CompanyPayload) {
  return apiPatch<{ company: Company }>(`/companies/${id}`, payload)
}

export function deleteCompany(id: string) {
  return apiDelete(`/companies/${id}`)
}

export function setCompanyMembers(id: string, userIds: string[]) {
  return apiPut<{ company: Company }>(`/companies/${id}/members`, { user_ids: userIds })
}

export function fetchCompanyProjects(id: string) {
  return apiGet<{ company: Company; projects: CompanyProjectRow[] }>(`/companies/${id}/projects`)
}
