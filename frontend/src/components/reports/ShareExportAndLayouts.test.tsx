import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const exportShare = vi.fn(() => Promise.resolve())
const renameLayout = vi.fn((id: string, name: string) => Promise.resolve({ layout: { id, name, layout: [], compare: false, days: 30 } }))
const duplicateLayout = vi.fn((id: string) => Promise.resolve({ layout: { id: `${id}-2`, name: 'x', layout: [], compare: false, days: 30 } }))

vi.mock('@/features/reportShares', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/reportShares')>()),
  fetchShares: () => Promise.resolve({
    shares: [{ id: 's1', name: 'Weekly', kind: 'live', status: 'active', template: 'executive', url: 'https://x/r/s1', view_count: 0, created_at: '2026-12-01T00:00:00Z', filters: {}, schedules: [], has_password: false }],
    templates: [{ key: 'executive', sections: {}, layout: [{ key: 'kpi_volume', on: true }] }], sections: [], money: [], presets: [], unavailable: [],
  }),
  fetchLayouts: () => Promise.resolve({ layouts: [{ id: 'l1', name: 'Mine', layout: [{ key: 'kpi_volume', on: true }], compare: false, days: 30 }] }),
  exportShare: (...args: unknown[]) => exportShare(...(args as [])),
  renameLayout: (id: string, name: string) => renameLayout(id, name),
  duplicateLayout: (id: string) => duplicateLayout(id),
}))

import { ShareTab } from './ShareTab'

describe('ShareTab export and layout library', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.clearAllMocks() })

  it('downloads a report as CSV and as Excel from its card', async () => {
    renderWithProviders(<ShareTab />)
    await waitFor(() => expect(screen.getByTestId('share-s1')).toBeInTheDocument())
    fireEvent.click(screen.getByTestId('share-export-csv'))
    await waitFor(() => expect(exportShare).toHaveBeenCalledWith('s1', 'csv', 'Weekly'))
    fireEvent.click(screen.getByTestId('share-export-xlsx'))
    await waitFor(() => expect(exportShare).toHaveBeenCalledWith('s1', 'xlsx', 'Weekly'))
  })

  it('renames and copies a saved layout', async () => {
    renderWithProviders(<ShareTab startOpen />)
    await waitFor(() => expect(screen.getByTestId('share-layout-rename')).toBeInTheDocument())
    fireEvent.click(screen.getByTestId('share-layout-copy'))
    await waitFor(() => expect(duplicateLayout).toHaveBeenCalledWith('l1'))
    fireEvent.click(screen.getByTestId('share-layout-rename'))
    fireEvent.change(screen.getByTestId('share-layout-name'), { target: { value: 'جديد' } })
    fireEvent.click(screen.getByTestId('share-layout-rename-save'))
    await waitFor(() => expect(renameLayout).toHaveBeenCalledWith('l1', 'جديد'))
  })
})
