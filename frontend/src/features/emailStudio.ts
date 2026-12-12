import { apiGet, apiPost, apiDelete } from '@/lib/api'

export const EMAIL_BLOCKS = ['heading', 'text', 'button', 'image', 'divider'] as const

export interface EmailBlock {
  type: (typeof EMAIL_BLOCKS)[number]
  text?: string | null
  url?: string | null
}

export interface EmailDesign {
  blocks?: EmailBlock[] | null
  accent?: string | null
  heading?: string | null
  button_label?: string | null
  button_url?: string | null
  show_logo?: boolean
}

export interface EmailDraft {
  subject: string
  body: string
  design: EmailDesign
}

export interface LoggedEmail {
  id: string
  lead_id: string | null
  lead_name: string | null
  to: string | null
  subject: string | null
  template_name: string | null
  status: 'pending' | 'sent' | 'delivered' | 'read' | 'failed'
  failure_reason: string | null
  scheduled_for: string | null
  sent_at: string | null
  read_at: string | null
  created_at: string
}

export function previewEmail(draft: EmailDraft) {
  return apiPost<{ subject: string; html: string }>('/message-templates/preview', draft)
}

export function testEmail(draft: EmailDraft) {
  return apiPost<{ sent_to: string }>('/message-templates/test', draft)
}

export function fetchEmailLog(status: string, page: number) {
  return apiGet<{ messages: LoggedEmail[]; counts: Record<string, number>; page: number; last_page: number }>(
    '/email-messages',
    { status: status || undefined, page },
  )
}

export function cancelScheduledEmail(leadId: string, messageId: string) {
  return apiDelete(`/leads/${leadId}/emails/${messageId}`)
}
