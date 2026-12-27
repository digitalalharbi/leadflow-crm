import { apiDelete, apiGet, apiPatch, apiPost } from '@/lib/api'

export type ScheduleFrequency = 'daily' | 'weekly' | 'monthly'

export interface ReportSchedule {
  id: string
  frequency: ScheduleFrequency
  /** 1 (Monday) … 7 (Sunday), for a weekly one. */
  weekday: number | null
  /** 1 … 28, for a monthly one. */
  month_day: number | null
  send_hour: number
  recipients: string[]
  /** Addresses of people in this workspace. */
  members: string[]
  /** Outside the workspace and not approved yet: nothing is sent to them. */
  pending: string[]
  message: string | null
  /** The figures travel as a file as well as the link. */
  attach: 'xlsx' | 'csv' | null
  enabled: boolean
  next_run_at: string | null
  last_run_at: string | null
  /** sent · stopped (the report was closed) · awaiting (outside addresses wait for approval) */
  last_status: 'sent' | 'stopped' | 'awaiting' | null
}

export interface ScheduleInput {
  frequency: ScheduleFrequency
  weekday?: number | null
  month_day?: number | null
  send_hour?: number
  recipients: string[]
  message?: string | null
  attach?: 'xlsx' | 'csv' | null
  enabled?: boolean
}

export const fetchSchedules = (shareId: string) => apiGet<{ schedules: ReportSchedule[] }>(`/report-shares/${shareId}/schedules`)
export const createSchedule = (shareId: string, body: ScheduleInput) => apiPost<{ schedule: ReportSchedule }>(`/report-shares/${shareId}/schedules`, body)
export const updateSchedule = (id: string, body: Partial<ScheduleInput>) => apiPatch<{ schedule: ReportSchedule }>(`/report-schedules/${id}`, body)
export const deleteSchedule = (id: string) => apiDelete<{ deleted: boolean }>(`/report-schedules/${id}`)
export const approveScheduleRecipients = (id: string, recipients: string[]) => apiPost<{ schedule: ReportSchedule }>(`/report-schedules/${id}/approve`, { recipients })
