import type { LeadMessage } from '@/types/api'

/**
 * How far one outbound message really got, in the words the provider can back:
 *
 * queued     waiting in our queue, or held for its time (nothing has left yet)
 * accepted   the provider took it — this is NOT delivery
 * delivered  the provider reports it reached the phone or the inbox
 * read       the provider reports it was read
 * failed     it did not leave or came back, with a reason
 * unknown    it was handed over and nothing came back for too long; a person checks, it is never sent again by itself
 *
 * Email gives no delivery receipt, so an email is at most `accepted` (or `delivered` when a receipt really arrived).
 */
export type SendState = 'queued' | 'accepted' | 'delivered' | 'read' | 'failed' | 'unknown'

/** A message still pending after this long without a word from the provider is of unknown outcome. */
export const UNKNOWN_AFTER_MS = 60 * 60 * 1000

export function sendStateOf(message: Pick<LeadMessage, 'direction' | 'status' | 'created_at' | 'scheduled_for' | 'deferred' | 'delivery' | 'sent_at'>, now = Date.now()): SendState | null {
  if (message.direction !== 'outbound') return null
  if (message.status === 'failed' || message.delivery === 'bounced' || message.delivery === 'failed') return 'failed'
  if (message.status === 'read') return 'read'
  if (message.status === 'delivered' || message.delivery === 'delivered' || message.delivery === 'opened') return 'delivered'
  if (message.status === 'sent') return 'accepted'
  // Pending: waiting for its time, or in the queue, or — if it has sat too long with no answer — unknown.
  if (message.scheduled_for || message.deferred) return 'queued'
  const age = now - new Date(message.created_at).getTime()

  return Number.isFinite(age) && age > UNKNOWN_AFTER_MS ? 'unknown' : 'queued'
}
