import { apiGet, apiPut } from '@/lib/api'

export type MilestoneKey = 'inbound' | 'first_attempt' | 'contacted' | 'qualified' | 'visit_booked' | 'visit_done' | 'negotiation' | 'reservation' | 'closed'

export interface Milestone { key: MilestoneKey; at: string | null; applies: boolean; result?: 'done' | 'no_show' | null }

export interface UnitAvailability { source: 'manual' | 'inventory_feed' | 'developer_confirmed'; verified_at: string | null; verified: boolean }

export interface OpportunityUnit {
  id: string; code: string; title: string | null; status: string; price: number | null; unit_type: string | null
  availability: UnitAvailability; can_offer?: boolean; held_for_this_customer?: boolean
}

export interface Opportunity {
  lead: { id: string; full_name: string; status: string }
  project: { id: string; name: string; template: string | null } | null
  template: boolean
  interest: {
    kind: 'buy' | 'rent' | 'invest' | null; property_type: string | null; unit_type: string | null; district: string | null; bedrooms: number | null
    area_sqm: number | null; budget_min: number | null; budget_max: number | null; timeline: string | null; financing: string | null
    payment_method: string | null; consent_note: string | null
  }
  priority: { level: 'high' | 'medium' | 'low' | null; points: number; basis: string; reasons: { key: string; points: number }[] }
  unit: OpportunityUnit | null
  candidates: OpportunityUnit[]
  value: { expected: number | null; reserved: number | null; realised: number | null }
  visits: { id: string; status: string; scheduled_at: string | null; outcome: string | null; happened: boolean }[]
  reservation: { id: string; status: string; expires_at: string | null; cancel_reason: string | null } | null
  today_task: { kind: 'task' | 'follow_up'; title: string | null; due_at: string; overdue: boolean } | null
  loss: { reason: string | null; note: string | null; at: string | null } | null
  milestones: Milestone[]
  next_stage: string | null
  history: { type: string; at: string | null; by: string | null; from: string | null; to: string | null; note: string | null }[]
}

export function fetchOpportunity(leadId: string) {
  return apiGet<{ opportunity: Opportunity }>(`/leads/${leadId}/opportunity`).then((d) => d.opportunity)
}

export const SALES_STAGES = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won', 'lost'] as const

export interface SalesTemplateState {
  template: 'real_estate' | null
  active: boolean
  config: {
    hold_days: number; stall_days: number; no_reply_hours: number; stages: string[]
    visit_rules: { rep_overlap: boolean; unit_overlap: boolean; capacity_per_slot: number | null; buffer_minutes: number }
  }
  stages: string[]
  fixed_stages: string[]
}

export function fetchSalesTemplate(projectId: string) {
  return apiGet<{ template: SalesTemplateState }>(`/projects/${projectId}/sales-template`).then((d) => d.template)
}

export type SalesTemplateInput = {
  template: 'real_estate' | null
  config?: {
    hold_days?: number; stall_days?: number; no_reply_hours?: number; stages?: string[]
    visit_rules?: { rep_overlap?: boolean; unit_overlap?: boolean; capacity_per_slot?: number | null; buffer_minutes?: number }
  }
}

export function saveSalesTemplate(projectId: string, input: SalesTemplateInput) {
  return apiPut<{ template: SalesTemplateState }>(`/projects/${projectId}/sales-template`, input).then((d) => d.template)
}
