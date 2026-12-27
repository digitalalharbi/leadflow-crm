import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { SilenceChips } from '@/components/integrations/command/SilenceChips'

const get = vi.fn()
const patch = vi.fn()
vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), apiGet: (url: string) => get(url), apiPatch: (url: string, body: unknown) => patch(url, body) }))

const board = (sources: Array<{ id: string; silence: { hours: number; owner: number | null } | null }>) => ({ sources, totals: { sources: sources.length, healthy: 0, attention: 0, awaiting: 0 }, generated_at: '2026-12-27T08:00:00Z' })

describe('SilenceChips', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    get.mockReset()
    patch.mockReset()
    patch.mockResolvedValue({})
  })

  it('marks the owner number of this source and offers automatic, hours and days as chips', async () => {
    get.mockResolvedValue(board([{ id: 'a1', silence: { hours: 24, owner: 24 } }]))
    renderWithProviders(<SilenceChips integrationId="a1" />)

    await waitFor(() => expect(screen.getByTestId('facts-silence')).toBeInTheDocument())
    expect(screen.getByTestId('silence-24')).toHaveAttribute('aria-pressed', 'true')
    expect(screen.getByTestId('silence-auto')).toHaveAttribute('aria-pressed', 'false')
    expect(screen.getByTestId('silence-auto')).toHaveTextContent('تلقائي')
    expect(screen.getByTestId('silence-6')).toHaveTextContent('6')
    expect(screen.getByTestId('silence-168')).toHaveTextContent('7')
  })

  it('reads automatic when the owner set nothing, and saves one press on that source only', async () => {
    get.mockResolvedValue(board([{ id: 'a1', silence: { hours: 72, owner: null } }, { id: 'b1', silence: { hours: 6, owner: 6 } }]))
    renderWithProviders(<SilenceChips integrationId="a1" />)

    await waitFor(() => expect(screen.getByTestId('silence-auto')).toHaveAttribute('aria-pressed', 'true'))
    fireEvent.click(screen.getByTestId('silence-12'))

    await waitFor(() => expect(patch).toHaveBeenCalledWith('/integrations/a1/silence', { hours: 12 }))
    expect(patch).toHaveBeenCalledTimes(1)
    // Pressing the chip already on does nothing.
    fireEvent.click(screen.getByTestId('silence-auto'))
    expect(patch).toHaveBeenCalledTimes(1)
  })

  it('draws nothing for a pulled source, an unknown one or a channel with no connection', async () => {
    get.mockResolvedValue(board([{ id: 'p1', silence: null }]))
    const { unmount } = renderWithProviders(<SilenceChips integrationId="p1" />)
    await waitFor(() => expect(get).toHaveBeenCalled())
    expect(screen.queryByTestId('facts-silence')).toBeNull()
    unmount()

    renderWithProviders(<SilenceChips integrationId={null} />)
    expect(screen.queryByTestId('facts-silence')).toBeNull()
  })
})
