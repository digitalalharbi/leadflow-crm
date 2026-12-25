import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { ReservationCard } from './ReservationCard'
import * as visits from '@/features/visits'
import type { Reservation } from '@/features/visits'

const reservation = (price: number | null) => ({
  id: 'r1', status: 'confirmed', moves: ['convert', 'release'], lead: { id: 'l1', full_name: 'Rana' }, project: null, expires_at: null,
  property: price === null ? null : { id: 'p1', title: 'Unit 4', price },
}) as unknown as Reservation

function show(row: Reservation) {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><ul><ReservationCard reservation={row} /></ul></MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('a sale from a reservation', () => {
  it('asks for its figure, starting from the unit price', async () => {
    const act = vi.spyOn(visits, 'actOnReservation').mockResolvedValue({ reservation: reservation(500000) })
    show(reservation(500000))

    fireEvent.click(screen.getByTestId('reservation-convert'))
    expect(act).not.toHaveBeenCalled()
    expect(screen.getByTestId('reservation-deal-value')).toHaveValue(500000)

    fireEvent.click(screen.getByTestId('reservation-convert-confirm'))
    await waitFor(() => expect(act).toHaveBeenCalledWith('r1', 'convert', { deal_value: 500000 }))
  })

  it('cannot be recorded without one when the unit has no price', () => {
    show(reservation(null))
    fireEvent.click(screen.getByTestId('reservation-convert'))

    expect(screen.getByTestId('reservation-convert-confirm')).toBeDisabled()
    fireEvent.change(screen.getByTestId('reservation-deal-value'), { target: { value: '750000' } })
    expect(screen.getByTestId('reservation-convert-confirm')).toBeEnabled()
  })
})

describe('a hold with a clock', () => {
  it('extends a pending hold and releases it only with a reason', async () => {
    const act = vi.spyOn(visits, 'actOnReservation').mockResolvedValue({ reservation: reservation(1) })
    show({ ...reservation(1), status: 'pending', moves: ['confirm', 'extend', 'release'] } as Reservation)

    fireEvent.click(screen.getByTestId('reservation-extend'))
    await waitFor(() => expect(act).toHaveBeenCalledWith('r1', 'extend', { days: 3 }))

    fireEvent.click(screen.getByTestId('reservation-release'))
    expect(screen.getByTestId('reservation-release-confirm')).toBeDisabled()
    fireEvent.click(screen.getByTestId('reservation-release-reason-changedMind'))
    fireEvent.click(screen.getByTestId('reservation-release-confirm'))
    await waitFor(() => expect(act).toHaveBeenCalledWith('r1', 'release', { reason: expect.any(String) }))
  })

  it('offers neither move to someone the server gave none', () => {
    show({ ...reservation(1), status: 'pending', moves: [] } as Reservation)
    expect(screen.queryByTestId('reservation-extend')).toBeNull()
    expect(screen.queryByTestId('reservation-release')).toBeNull()
  })

  it('is red when the hold lapses within a day and keeps its moves', () => {
    const soon = { ...reservation(500000), status: 'pending', moves: ['confirm', 'extend', 'release'], expires_at: new Date(Date.now() + 3_600_000).toISOString(), reserved_at: new Date(Date.now() - 86_400_000).toISOString() } as unknown as Reservation
    show(soon)
    expect(screen.getByTestId('reservation-r1')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('reservation-extend')).toBeInTheDocument()
  })
})
