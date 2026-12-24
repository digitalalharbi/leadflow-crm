import { apiPost } from '@/lib/api'
import type { LeadMessage } from '@/types/api'

export type CheckKey = 'connected' | 'contact' | 'opt_out' | 'bounced' | 'window' | 'burst' | 'quiet_hours' | 'duplicate' | 'placeholders'
export type CheckLevel = 'ok' | 'warn' | 'block'

export interface PreflightCheck { key: CheckKey; level: CheckLevel; detail?: unknown }
export interface Preflight { can_send: boolean; checks: PreflightCheck[] }

/** Every rule the server would apply to this send, read before anything is sent. */
export function preflightSend(leadId: string, payload: { channel: 'whatsapp' | 'email'; body?: string; subject?: string; template_uuid?: string; scheduled_for?: string }) {
  return apiPost<Preflight>(`/leads/${leadId}/messages/preflight`, payload)
}

/** A person sends a failed message again; the answer is the same message, with what came of it. */
export function retryLeadMessage(leadId: string, messageId: string) {
  return apiPost<{ message: LeadMessage }>(`/leads/${leadId}/messages/${messageId}/retry`, {})
}
