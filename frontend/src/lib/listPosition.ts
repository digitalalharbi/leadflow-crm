import type { LeadFilters } from '@/features/leads'

/**
 * Where the customers list was when a lead was opened: the filters, the search, the page and how far it had scrolled.
 * Coming BACK (history pop) restores it; a fresh visit from the menu never does, so nobody lands in a stale filter.
 * Kept in the tab only, for half an hour.
 */
export interface ListPosition {
  filters: LeadFilters
  search: string
  scroll: number
  pageScroll: number
  at: number
}

const KEY = 'mohtam.leads.position'
const MAX_AGE_MS = 30 * 60 * 1000

export function saveListPosition(position: Omit<ListPosition, 'at'>): void {
  try {
    sessionStorage.setItem(KEY, JSON.stringify({ ...position, at: Date.now() }))
  } catch {
    /* a full or blocked storage only costs the shortcut */
  }
}

export function readListPosition(now = Date.now()): ListPosition | null {
  try {
    const raw = sessionStorage.getItem(KEY)
    if (!raw) return null
    const value = JSON.parse(raw) as ListPosition

    return value && typeof value.at === 'number' && now - value.at <= MAX_AGE_MS && value.filters ? value : null
  } catch {
    return null
  }
}

export function clearListPosition(): void {
  try {
    sessionStorage.removeItem(KEY)
  } catch {
    /* nothing to clear */
  }
}
