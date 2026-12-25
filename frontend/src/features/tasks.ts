import { apiGet, apiPatch, apiPost } from '@/lib/api'

export type TaskPriority = 'low' | 'normal' | 'high' | 'urgent'

export interface TaskRow {
  id: string
  title: string
  notes: string | null
  due_at: string | null
  priority: TaskPriority
  status: 'open' | 'done' | 'cancelled'
  overdue: boolean
  completed_at: string | null
  lead: { id: string; name: string } | null
  project: { id: string; name: string } | null
  assignee: { id: string; name: string } | null
}

/**
 * The server's `boolean` rule takes 1 and 0, not the word "true" a query string carries from a JS boolean: sent as `true` it
 * answered 422 and the follow-ups screen never showed the tasks due today.
 */
export const taskQuery = (params: { bucket?: 'overdue' | 'today' | 'upcoming' | 'open' | 'done'; mine?: boolean; lead?: string }) => ({
  ...params,
  mine: params.mine === undefined ? undefined : params.mine ? 1 : 0,
})

export const fetchTasks = (params: { bucket?: 'overdue' | 'today' | 'upcoming' | 'open' | 'done'; mine?: boolean; lead?: string }) =>
  apiGet<TaskRow[]>('/tasks', taskQuery(params))

export const createTask = (body: { title: string; lead?: string; due_at?: string | null; priority?: TaskPriority }) => apiPost<TaskRow>('/tasks', body)

export const completeTask = (id: string) => apiPatch<TaskRow>(`/tasks/${id}`, { status: 'done' })
