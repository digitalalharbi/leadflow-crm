import { screen, waitFor } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { AttributionGapsBoard } from './AttributionGapsBoard'

const gaps = {
  platform: null, total: 713, sampled: 200, by_platform: { snapchat: 713 }, by_provider: { google_sheets: 700, webhook: 13 },
  reasons: [
    { reason: 'fixable_payload', count: 0, action: 'repair' }, { reason: 'fixable_structure', count: 20, action: 'repair' }, { reason: 'ids_not_synced', count: 0, action: 'sync_account' },
    { reason: 'partial_names', count: 0, action: 'fix_feed' }, { reason: 'no_attribution_keys', count: 180, action: 'fix_feed' }, { reason: 'empty_payload', count: 0, action: 'create_link' },
  ],
  reasons_by_provider: {}, payload_keys: [{ key: 'form_tab', count: 180 }],
}
let answer: unknown = gaps

vi.mock('@/lib/api', async (original) => ({ ...(await original<typeof import('@/lib/api')>()), apiGet: vi.fn(() => Promise.resolve(answer)) }))

describe('Why leads have no campaign', () => {
  it('draws one bar of causes with their counts, the sources they came from and the fields the feed did send', async () => {
    renderWithProviders(<AttributionGapsBoard />)

    expect(await screen.findAllByTestId('gap-reason')).toHaveLength(2)
    expect(screen.getByTestId('gap-bar').children).toHaveLength(2)
    expect(screen.getByTestId('gap-providers')).toHaveTextContent('google_sheets')
    expect(screen.getByTestId('gap-keys')).toHaveTextContent('form_tab')
  })

  it('shows nothing when no paid lead lacks a campaign', async () => {
    answer = { ...gaps, total: 0, by_platform: {}, by_provider: {}, reasons: gaps.reasons.map((r) => ({ ...r, count: 0 })), payload_keys: [] }
    const { container } = renderWithProviders(<AttributionGapsBoard />)

    await waitFor(() => expect(container.querySelector('[data-testid="attribution-gaps"]')).toBeNull())
  })
})
