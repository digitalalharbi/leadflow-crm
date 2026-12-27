import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { PaceBoard } from './PaceBoard'

const fetchSalesPace = vi.fn()
vi.mock('@/features/workspace360', () => ({ fetchSalesPace: (w: string) => fetchSalesPace(w) }))
vi.mock('@/stores/auth', () => ({ useAuth: (sel: (s: unknown) => unknown) => sel({ user: { role: 'admin' } }) }))
vi.mock('@/lib/permissions', () => ({ isExternal: () => false }))

const cell = (count: number) => ({ count, href: `/leads?x=${count}` })
const data = (rows: unknown[]) => ({ window: 'day', from: '2026-12-27', to: '2026-12-27', days: 1, rows })

function renderBoard() {
  return render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><PaceBoard /></MemoryRouter></QueryClientProvider>)
}

describe('PaceBoard', () => {
  beforeEach(() => fetchSalesPace.mockReset())

  it('links every figure to its list, shows a verdict only when there is a goal, and switches the window by a chip', async () => {
    fetchSalesPace.mockResolvedValue(data([
      { kind: 'person', id: 'a', name: 'أحمد', received: cell(5), attempted: cell(4), reached: cell(2), won: cell(1), expected_won: 3, pace: 'behind' },
      { kind: 'person', id: 'b', name: 'خالد', received: cell(1), attempted: cell(0), reached: cell(0), won: cell(0), expected_won: null, pace: null },
    ]))
    renderBoard()

    expect((await screen.findByTestId('pace-a-received')).getAttribute('href')).toBe('/leads?x=5')
    expect(screen.getByTestId('pace-a-verdict')).toBeTruthy()
    expect(screen.queryByTestId('pace-b-verdict')).toBeNull()

    fireEvent.click(screen.getByTestId('pace-window-week'))
    await waitFor(() => expect(fetchSalesPace).toHaveBeenCalledWith('week'))
  })

  it('shows nothing when there is nobody to show', async () => {
    fetchSalesPace.mockResolvedValue(data([]))
    renderBoard()
    await waitFor(() => expect(screen.queryByTestId('sales-pace')).toBeNull())
  })
})
