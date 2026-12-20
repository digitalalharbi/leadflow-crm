import { apiGet, apiPost } from '@/lib/api'
import type { MessageTemplate } from '@/types/api'
import type { EmailDesign } from '@/features/emailStudio'

/* ------------------------------------------------------------- library */

export const STAGES = ['first_contact', 'no_answer', 'follow_up', 'appointment_reminder', 'post_visit', 'reactivation', 'thank_you'] as const
export type Stage = (typeof STAGES)[number]

export interface LibraryEntry {
  key: string
  stage: Stage
  channel: 'whatsapp' | 'email'
  name: string
  subject: string | null
  body: string
  design: EmailDesign | null
  /** The workspace's own copy, when it already holds one. */
  installed_id: string | null
}

export function fetchLibrary() {
  return apiGet<{ stages: Stage[]; entries: LibraryEntry[] }>('/message-templates/library')
}

export const GALLERY_LAYOUTS = ['welcome', 'follow_up', 'appointment', 'thank_you'] as const
export type GalleryLayout = (typeof GALLERY_LAYOUTS)[number]

export interface GalleryEntry {
  key: string
  layout: GalleryLayout
  language: 'ar' | 'en'
  name: string
  subject: string
  body: string
  design: EmailDesign
  installed_id: string | null
}

export function fetchGallery() {
  return apiGet<{ layouts: GalleryLayout[]; entries: GalleryEntry[] }>('/message-templates/gallery')
}

export function installFromGallery(keys: string[]) {
  return apiPost<{ installed: string[] }>('/message-templates/gallery/install', { keys })
}

export function installFromLibrary(keys: string[]) {
  return apiPost<{ installed: string[] }>('/message-templates/library/install', { keys })
}

/** What a placeholder reads as in a preview that has no lead behind it; a missing value takes the writer's own fallback. */
const SAMPLE: Record<string, string> = {
  name: 'خالد', agent: 'نواف', company: 'شركتك', project: 'أبراج النخيل', city: 'الرياض', price: '850,000',
  facts: 'الموقع: شمال الرياض', appointment_time: '2026/12/24 الساعة 5:00 مساءً',
}

export function sampleFill(text: string): string {
  return text
    .replace(/\{\{\s*([a-z_]+)\s*(?:\|([^{}]*))?\}\}/gi, (_all, key: string, fallback?: string) => SAMPLE[key.toLowerCase()] ?? (fallback ?? '').trim())
    .replace(/\{\{[^}\n]*\}?\}?/g, '')
    .trim()
}

/* ------------------------------------------------------------- approval */

export const APPROVAL = ['draft', 'pending', 'approved', 'rejected'] as const
export type Approval = (typeof APPROVAL)[number]

export function setApproval(id: string, status: Approval, reason?: string) {
  return apiPost<{ template: MessageTemplate }>(`/message-templates/${id}/approval`, { status, reason })
}

export function previewWhatsapp(body: string) {
  return apiPost<{ body: string }>('/message-templates/preview-text', { body })
}

/* ------------------------------------------------------------- delivery */

export type Actor = 'owner' | 'admin' | 'rep' | 'none'
export type ReasonKind = 'setup' | 'consent' | 'delivery'

export const REASONS = [
  'mail_credentials', 'whatsapp_not_connected', 'no_project_files', 'template_not_approved', 'opted_out',
  'window_closed', 'invalid_number', 'rate_limited', 'provider_error', 'other',
] as const
export type Reason = (typeof REASONS)[number]

export interface FailureGroup { group: Reason; kind: ReasonKind; actor: Actor; count: number; last_at?: string | null }

export interface ChannelDelivery {
  total: number
  sent: number
  /** Null where the provider gives no such signal: shown as a dash, never as zero. */
  delivered: number | null
  read: number | null
  replied: number | null
  failed: number
  pending: number
  simulated: number
  signals: { delivered: boolean; read: boolean }
  failures: FailureGroup[]
}

export interface TemplateDelivery {
  id: string
  name: string
  channel: 'whatsapp' | 'email'
  total: number
  sent: number
  delivered: number | null
  read: number
  replied: number
  failed: number
}

export interface DeliveryData {
  days: number
  reply_days: number
  channels: Partial<Record<'whatsapp' | 'email', ChannelDelivery>>
  templates: TemplateDelivery[]
}

export function fetchDelivery(days: number, channel: '' | 'whatsapp' | 'email') {
  return apiGet<DeliveryData>('/messaging/delivery', { days, channel: channel || undefined })
}
