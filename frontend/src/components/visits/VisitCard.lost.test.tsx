import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { VisitCard } from './VisitCard'
import * as visits from '@/features/visits'
import * as leads from '@/features/leads'
import type { Visit } from '@/features/visits'

const visit = { id: 'v1', status: 'completed', outcome: null, moves: [], lead: { id: 'l1', full_name: 'Rana' }, project: null, property: null, requested_at: null, scheduled_at: null, is_past: true } as unknown as Visit

function show() {
  render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ul><VisitCard visit={visit} /></ul></MemoryRouter></QueryClientProvider>)
}

describe('a visit that ends in a loss', () => {
  it('saves nothing until a reason is chosen, then sends it', async () => {
    vi.spyOn(leads, 'fetchLostReasons').mockResolvedValue([{ id: 'r1', label: 'Budget', is_active: true }])
    const save = vi.spyOn(visits, 'recordVisitOutcome').mockResolvedValue({ appointment: visit })
    show()

    fireEvent.click(screen.getByTestId('visit-result'))
    fireEvent.click(screen.getByTestId('visit-outcome-lost'))
    expect(save).not.toHaveBeenCalled()
    expect(screen.getByTestId('visit-lost-save')).toBeDisabled()

    fireEvent.click(await screen.findByTestId('outcome-lost-reason-r1'))
    fireEvent.click(screen.getByTestId('visit-lost-save'))
    await waitFor(() => expect(save).toHaveBeenCalledWith('v1', { outcome: 'lost', lost_reason_id: 'r1' }))
  })

  it('records the other results with one press, no reason asked', async () => {
    const save = vi.spyOn(visits, 'recordVisitOutcome').mockResolvedValue({ appointment: visit })
    show()
    fireEvent.click(screen.getByTestId('visit-result'))
    fireEvent.click(screen.getByTestId('visit-outcome-interested'))
    await waitFor(() => expect(save).toHaveBeenCalledWith('v1', { outcome: 'interested' }))
  })
})
