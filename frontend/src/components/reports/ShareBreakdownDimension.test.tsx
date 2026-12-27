import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const create = vi.fn((body: unknown) => Promise.resolve({ share: { id: 'n1', name: 'x', kind: 'live', status: 'active', template: 'executive', url: 'https://x/r/n1', view_count: 0, created_at: '2026-12-01T00:00:00Z' }, body }))
const layout = (on: boolean) => [{ key: 'kpi_volume', on: true, visible_to: 'public', days: null }, { key: 'breakdown', on, visible_to: 'public', days: null }]
const state = { on: true }

vi.mock('@/features/reportShares', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/reportShares')>()),
  fetchShares: () => Promise.resolve({ shares: [], templates: [{ key: 'executive', sections: {}, layout: layout(state.on) }], sections: [], money: [], presets: [], unavailable: [], components: [] }),
  fetchLayouts: () => Promise.resolve({ layouts: [] }),
  createShare: (body: unknown) => create(body),
}))
vi.mock('@/features/breakdown', () => ({
  useBreakdown: () => ({ data: { dimension: 'platform', total: 0, rows: [], dimensions: [{ key: 'platform', label: null, kind: 'column' }, { key: 'cf:rooms', label: 'عدد الغرف', kind: 'field' }] } }),
}))

import { ShareTab } from './ShareTab'

describe('the breakdown section is cut by a dimension chosen in the link builder', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.clearAllMocks() })

  it('offers the workspace dimensions only while the section is on, and saves the choice in the filters', async () => {
    state.on = true
    renderWithProviders(<ShareTab startOpen />)
    await waitFor(() => expect(screen.getByTestId('share-breakdown-dimension-cf:rooms')).toBeInTheDocument())
    fireEvent.click(screen.getByTestId('share-breakdown-dimension-cf:rooms'))
    fireEvent.change(screen.getByTestId('share-name'), { target: { value: 'غرف' } })
    fireEvent.click(screen.getByTestId('share-save'))
    await waitFor(() => expect(create).toHaveBeenCalled())
    expect((create.mock.calls[0][0] as { filters: { dimension?: string } }).filters.dimension).toBe('cf:rooms')
  })

  it('shows no chooser, and sends no dimension, when the section is hidden', async () => {
    state.on = false
    renderWithProviders(<ShareTab startOpen />)
    await waitFor(() => expect(screen.getByTestId('share-name')).toBeInTheDocument())
    expect(screen.queryByTestId('share-breakdown-dimension-cf:rooms')).toBeNull()
    fireEvent.change(screen.getByTestId('share-name'), { target: { value: 'بلا' } })
    fireEvent.click(screen.getByTestId('share-save'))
    await waitFor(() => expect(create).toHaveBeenCalled())
    expect((create.mock.calls[0][0] as { filters: unknown }).filters).toBeNull()
  })
})
