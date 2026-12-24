import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const create = vi.fn((body: unknown) => Promise.resolve({ share: { id: 'n1', name: 'x', kind: 'live', status: 'active', template: 'executive', url: 'https://x/r/n1', view_count: 0, created_at: '2026-12-01T00:00:00Z' }, body }))

vi.mock('@/features/reportShares', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/reportShares')>()),
  fetchShares: () => Promise.resolve({
    shares: [],
    templates: [{ key: 'executive', sections: {}, layout: [{ key: 'kpi_volume', on: true, visible_to: 'public', days: null }, { key: 'attribution', on: true, visible_to: 'public', days: null }] }],
    sections: [], money: [], presets: [], unavailable: [],
    components: [
      { key: 'kpi_volume', type: 'card', money: false, metrics: ['leads', 'won'], money_metrics: [], by_platform: true },
      { key: 'attribution', type: 'section', money: false, metrics: [], money_metrics: [], by_platform: false },
    ],
  }),
  fetchLayouts: () => Promise.resolve({ layouts: [] }),
  createShare: (body: unknown) => create(body),
}))

import { ShareTab } from './ShareTab'

describe('a component can be narrowed to its own sources', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.clearAllMocks() })

  it('offers source chips only to a component that can be cut by platform, and saves the choice on that component alone', async () => {
    renderWithProviders(<ShareTab startOpen />)
    await waitFor(() => expect(screen.getByTestId('share-sources-kpi_volume')).toBeInTheDocument())
    expect(screen.queryByTestId('share-sources-attribution')).toBeNull()

    const tiktok = screen.getByTestId('share-source-kpi_volume-tiktok')
    expect(tiktok).toHaveAttribute('aria-pressed', 'true')
    fireEvent.click(tiktok)
    expect(screen.getByTestId('share-source-kpi_volume-tiktok')).toHaveAttribute('aria-pressed', 'false')
    expect(screen.getByTestId('share-source-kpi_volume-meta')).toHaveAttribute('aria-pressed', 'true')

    fireEvent.change(screen.getByTestId('share-name'), { target: { value: 'مصادر' } })
    fireEvent.click(screen.getByTestId('share-save'))
    await waitFor(() => expect(create).toHaveBeenCalled())
    const body = create.mock.calls[0][0] as { layout: { key: string; options?: { platforms?: string[] } }[] }
    const volume = body.layout.find((r) => r.key === 'kpi_volume')
    const other = body.layout.find((r) => r.key === 'attribution')
    expect(volume?.options?.platforms).toBeDefined()
    expect(volume?.options?.platforms).not.toContain('tiktok')
    expect(other?.options).toBeUndefined()
  })
})
