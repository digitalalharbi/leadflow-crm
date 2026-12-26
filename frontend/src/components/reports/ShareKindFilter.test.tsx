import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const share = (id: string, kind: 'live' | 'snapshot') => ({
  id, name: id, kind, status: 'active', template: 'executive', url: `https://x/r/${id}`, view_count: 0, created_at: '2026-12-01T00:00:00Z',
  filters: {}, schedules: [], has_password: false,
})

vi.mock('@/features/reportShares', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/reportShares')>()),
  fetchShares: () => Promise.resolve({ shares: [share('live-1', 'live'), share('saved-1', 'snapshot')], templates: [{ key: 'executive', sections: {}, layout: [] }], sections: [], money: [], presets: [], unavailable: [] }),
}))

import { ShareTab } from './ShareTab'

describe('ShareTab live and saved filter', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows everything first, then only saved reports on the saved chip', async () => {
    renderWithProviders(<ShareTab />)
    await waitFor(() => expect(screen.getByTestId('share-live-1')).toBeInTheDocument())
    expect(screen.getByTestId('share-saved-1')).toBeInTheDocument()
    // The chip's number is the length of the list under it.
    expect(screen.getByTestId('share-kind-filter-all')).toHaveTextContent('2')
    expect(screen.getByTestId('share-list').querySelectorAll(':scope > li')).toHaveLength(2)
    fireEvent.click(screen.getByTestId('share-kind-filter-saved'))
    expect(screen.queryByTestId('share-live-1')).toBeNull()
    expect(screen.getByTestId('share-saved-1')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('share-kind-filter-live'))
    expect(screen.getByTestId('share-live-1')).toBeInTheDocument()
    expect(screen.queryByTestId('share-saved-1')).toBeNull()
  })

  it('shares an active link on WhatsApp with its name and address, opened without a referrer', async () => {
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    renderWithProviders(<ShareTab />)
    await waitFor(() => expect(screen.getByTestId('share-live-1')).toBeInTheDocument())

    fireEvent.click(screen.getAllByTestId('share-whatsapp')[0])
    expect(open).toHaveBeenCalledTimes(1)
    const [url, target, features] = open.mock.calls[0]
    expect(String(url)).toMatch(/^https:\/\/wa\.me\/\?text=/)
    expect(decodeURIComponent(String(url))).toContain('https://x/r/live-1')
    expect(target).toBe('_blank')
    expect(features).toBe('noopener,noreferrer')
  })
})
