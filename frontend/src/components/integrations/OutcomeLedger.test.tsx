import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { OutcomeLedger } from './OutcomeLedger'
import { capabilitiesQuery, ledgerDetailQuery, ledgerQuery, type CapabilityRow, type LedgerItem } from '@/features/outcomeLedger'

const matrix: CapabilityRow[] = [
  { platform: 'meta', approved: false, note: 'dataset_with_capi_token', needs: null, events: { qualified: 'supported', appointment: 'supported', won: 'supported', interested: 'supported', reservation: 'supported' } },
  { platform: 'tiktok', approved: false, note: 'event_names_not_confirmed', needs: null, events: { qualified: 'unverified', appointment: 'unverified', won: 'unverified', interested: 'unverified', reservation: 'unverified' } },
]

const item = (over: Partial<LedgerItem> = {}): LedgerItem => ({
  event_id: 'mhtm_' + 'a'.repeat(32), platform: 'meta', event: 'won', status: 'awaiting_provider_approval', reason: 'provider_not_approved',
  value: '1000.00', currency: 'SAR', value_basis: 'estimated', consent_state: 'unknown', occurred_at: '2026-12-24T10:00:00Z', sent_at: null, attempts: 0,
  lead: { id: 'l1', name: 'عميل تجريبي' }, project: null, ...over,
})

function setup(items: LedgerItem[]) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  client.setQueryData(capabilitiesQuery.queryKey, matrix)
  client.setQueryData(ledgerQuery('', '').queryKey, { items, totals: { awaiting_provider_approval: items.length }, meta: { page: 1, last_page: 1, total: items.length } })
  client.setQueryData(ledgerDetailQuery(items[0]?.event_id ?? 'x').queryKey, {
    item: items[0],
    preview: { event_id: items[0]?.event_id, event_name: 'Purchase', fields: ['data'], identifiers: ['phone', 'email'], value: '1000.00', currency: 'SAR', value_basis: 'estimated', consent_state: 'unknown', would_send: false, held_because: 'provider_not_approved', capability: 'supported' },
    attempts: [],
  })
  return render(<QueryClientProvider client={client}><OutcomeLedger /></QueryClientProvider>)
}

describe('OutcomeLedger', () => {
  it('shows every platform with its approval, and draws unconfirmed events apart from confirmed ones', () => {
    setup([item()])
    expect(screen.getByTestId('capability-meta').getAttribute('data-approved')).toBe('false')
    const tiktok = screen.getByTestId('capability-tiktok')
    expect(tiktok.querySelectorAll('[data-state="unverified"]').length).toBe(5)
    expect(screen.getByTestId('capability-meta').querySelectorAll('[data-state="supported"]').length).toBe(5)
  })

  it('lists outcomes with the status they are in and no identifier', () => {
    setup([item()])
    const row = screen.getByTestId(`ledger-row-mhtm_${'a'.repeat(32)}`)
    expect(row.getAttribute('data-status')).toBe('awaiting_provider_approval')
    expect(row.textContent).toContain('عميل تجريبي')
    expect(row.textContent).not.toMatch(/\+?966\d{8}/)
  })

  it('says so when nothing has been recorded, instead of an empty box', () => {
    setup([])
    expect(screen.getByTestId('ledger-empty')).toBeTruthy()
  })

  it('opens the preview with why it is held, and offers a retry', async () => {
    setup([item()])
    fireEvent.click(screen.getByTestId(`ledger-row-mhtm_${'a'.repeat(32)}`))
    await waitFor(() => expect(screen.getByTestId('ledger-preview')).toBeTruthy())
    expect(screen.getByTestId('ledger-verdict').textContent).toBeTruthy()
    expect(screen.getByTestId('ledger-retry')).toBeTruthy()
    expect(screen.getByTestId('ledger-attempts').textContent).toBeTruthy()
    vi.clearAllMocks()
  })
})
