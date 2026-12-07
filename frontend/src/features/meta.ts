import { apiPost } from '@/lib/api'

/**
 * Starts the Meta consent flow. The answer is a URL on Meta's own domain; the
 * callback lands on the API and sends the browser back to Integrations with the
 * result in the query string.
 */
export function startMetaAuthorization() {
  return apiPost<{ url: string }>('/integrations/meta/authorize')
}

export function disconnectMeta() {
  return apiPost('/integrations/meta/disconnect')
}
