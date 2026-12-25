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
export const SAMPLE: Record<string, string> = {
  name: 'خالد', agent: 'نواف', company: 'شركتك', project: 'أبراج النخيل', city: 'الرياض', price: '850,000',
  facts: 'الموقع: شمال الرياض', appointment_time: '2026/12/24 الساعة 5:00 مساءً',
}

export type VariableValues = Record<string, string>

/** Half-typed or unknown braces never reach a reader. */
const plain = (chunk: string) => chunk.replace(/\{\{[^}\n]*\}?\}?/g, '')

const PLACEHOLDER = /\{\{\s*([a-z_]+)\s*(?:\|([^{}]*))?\}\}/gi

/** The placeholders a set of messages uses and a preview can fill, in the order the library lists them. */
export function variablesIn(texts: (string | null | undefined)[]): string[] {
  const used = new Set<string>()
  for (const text of texts) {
    for (const match of (text ?? '').matchAll(PLACEHOLDER)) used.add(match[1].toLowerCase())
  }
  return Object.keys(SAMPLE).filter((key) => used.has(key))
}

export interface FilledPart { text: string; variable?: string }

/**
 * The message cut into plain words and filled-in values, so a preview can show which words came from a variable.
 * A value left empty falls back to the writer's own fallback, then to nothing; half-typed braces never survive.
 */
export function fillParts(text: string, values: VariableValues = SAMPLE): FilledPart[] {
  const parts: FilledPart[] = []
  let last = 0

  for (const match of text.matchAll(PLACEHOLDER)) {
    const key = match[1].toLowerCase()
    const value = (values[key] ?? '').trim() || (match[2] ?? '').trim()
    if (match.index > last) parts.push({ text: plain(text.slice(last, match.index)) })
    if (value) parts.push({ text: value, variable: key in SAMPLE ? key : undefined })
    last = match.index + match[0].length
  }
  if (last < text.length) parts.push({ text: plain(text.slice(last)) })

  const merged = parts.filter((part) => part.text !== '')
  if (merged.length > 0) {
    merged[0] = { ...merged[0], text: merged[0].text.trimStart() }
    merged[merged.length - 1] = { ...merged[merged.length - 1], text: merged[merged.length - 1].text.trimEnd() }
  }
  return merged.filter((part) => part.text !== '')
}

export function fillWith(text: string, values: VariableValues): string {
  return fillParts(text, values).map((part) => part.text).join('')
}

export function sampleFill(text: string): string {
  return fillWith(text, SAMPLE)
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
  /** False where nothing could carry a customer's answer back; then `replied` is null and `replies_blocker` says why. */
  replies_measurable?: boolean
  replies_blocker?: 'no_inbound_address' | 'channel_not_connected' | null
  failed: number
  /** Email only; null on a channel that has no bounce signal. */
  bounced?: number | null
  /** Customers who asked to stop on this channel in the window. */
  opted_out?: number | null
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
  replied: number | null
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

export interface AffectedLead { id: string; name: string | null; at: string | null; reason: string | null }

export function fetchAffectedLeads(days: number, channel: 'whatsapp' | 'email', group: Reason | 'opt_out') {
  return apiGet<{ leads: AffectedLead[] }>('/messaging/delivery/leads', { days, channel, group })
}

/* ------------------------------------------------------- sender domain */

export type RecordState = 'ok' | 'missing' | 'error' | 'unknown'

export interface SenderDomain {
  /** unchecked: nothing of ours to read · unreachable: the resolver answered nothing, so absence is not proven. */
  state: 'ok' | 'partial' | 'unchecked' | 'unreachable'
  reason: 'no_sender' | 'shared_domain' | 'resolver' | null
  provider: string
  address: string | null
  domain: string | null
  records: { spf: RecordState; dkim: RecordState; dmarc: RecordState } | null
}

export function fetchSenderDomain() {
  return apiGet<SenderDomain>('/messaging/sender-domain')
}

/** Sends one message to the signed-in person's own address; there is no way to name another recipient. */
export function sendTestToMyself() {
  return apiPost<{ sent_to: string; from: string; simulated: boolean }>('/messaging/test-send', {})
}
