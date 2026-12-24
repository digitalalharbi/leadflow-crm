import { fireEvent, screen, waitFor } from '@testing-library/react'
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

const run = {
  platform: null, complete: true, token: 'a'.repeat(40), can_apply: true,
  counts: { scanned: 8, matched: 2, enriched: 2, unmatched: 3, duplicate: 1 },
  effect: { before: { leads: 8, with_campaign: 1, unknown: 7 }, after: { leads: 8, with_campaign: 3, unknown: 5 }, campaigns: [{ name: 'حملة الشتاء', before: 0, after: 1, delta: 1 }] },
}
const apiPost = vi.fn(() => Promise.resolve({ applied: 4, skipped: 0, matches_preview: true, actual_after: run.effect.after }))

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: vi.fn((url: string) => Promise.resolve(url.includes('attribution-run') ? run : answer)),
  apiPost: (...args: unknown[]) => (apiPost as unknown as (...a: unknown[]) => unknown)(...args),
}))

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

  it('previews first, then applies only after a second press, sending the previewed token', async () => {
    answer = gaps
    renderWithProviders(<AttributionGapsBoard />)

    fireEvent.click(await screen.findByTestId('run-preview'))
    expect(await screen.findByTestId('run-matched')).toHaveTextContent('2')
    expect(screen.getByTestId('run-unmatched')).toHaveTextContent('3')
    expect(screen.getByTestId('run-duplicate')).toHaveTextContent('1')
    expect(screen.getByTestId('run-effect')).toHaveTextContent('7')
    expect(apiPost).not.toHaveBeenCalled()

    fireEvent.click(screen.getByTestId('run-apply'))
    expect(apiPost).not.toHaveBeenCalled()
    fireEvent.click(await screen.findByTestId('run-confirm'))

    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/data-quality/attribution-run/apply', { platform: null, token: run.token, confirm: true }))
  })

  it('offers no apply to someone who may not repair', async () => {
    answer = gaps
    run.can_apply = false
    renderWithProviders(<AttributionGapsBoard />)

    fireEvent.click(await screen.findByTestId('run-preview'))
    await screen.findByTestId('run-panel')
    expect(screen.queryByTestId('run-apply')).toBeNull()
    run.can_apply = true
  })
})
