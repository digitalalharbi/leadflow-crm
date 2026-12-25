import { apiGet, apiPost } from '@/lib/api'
import type { AppNotification } from '@/types/api'
import type { AlertCategory } from '@/features/notificationPrefs'

export type NotificationSeverity = 'critical' | 'warning' | 'info'
export type ReadFilter = 'all' | 'unread'

export interface NotificationFilters {
  read: ReadFilter
  severity: '' | NotificationSeverity
  category: '' | AlertCategory
  q: string
  /** A project's id: only alerts about that project's leads. */
  project?: string
}

export interface NotificationPage {
  notifications: AppNotification[]
  unread_count: number
  meta: { page: number; per_page: number; total: number; has_more: boolean }
  /** What is still unread, by how serious and by kind: the number each filter chip would show. */
  counts: { severity: Partial<Record<NotificationSeverity, number>>; category: Record<string, number> }
}

export const PAGE_SIZE = 20

export function fetchNotificationPage(filters: NotificationFilters, page: number) {
  const params: Record<string, unknown> = { page, per_page: PAGE_SIZE }
  if (filters.read !== 'all') params.read = filters.read
  if (filters.severity) params.severity = filters.severity
  if (filters.category) params.category = filters.category
  if (filters.q.trim()) params.q = filters.q.trim()
  if (filters.project) params.project = filters.project

  return apiGet<NotificationPage>('/notifications', params)
}

export const markNotificationRead = (id: string) => apiPost(`/notifications/${id}/read`)
export const markNotificationUnread = (id: string) => apiPost(`/notifications/${id}/unread`)
export const markAllNotificationsRead = (scope: { severity?: string; category?: string } = {}) => apiPost('/notifications/read-all', scope)

/**
 * Where a notification leads: the exact place it is about. A link that stays inside the lead it names (the
 * conversation a customer replied in) wins; else the lead; else the screen the link names; else nowhere.
 */
export function notificationTarget(n: AppNotification): string | null {
  const link = typeof n.data.link === 'string' && n.data.link.startsWith('/') ? n.data.link : null
  if (n.data.lead_id) return link?.startsWith(`/leads/${n.data.lead_id}`) ? link : `/leads/${n.data.lead_id}`
  return typeof n.data.link === 'string' && n.data.link.startsWith('/') ? n.data.link : null
}
