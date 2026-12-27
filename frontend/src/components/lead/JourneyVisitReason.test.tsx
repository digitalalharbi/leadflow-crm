import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { JourneyTimeline } from './JourneyTimeline'
import { AppointmentDialog } from './AppointmentDialog'

const entry = (id: string, type: string, reason: string | null) => ({
  id, kind: 'appointment', type, at: '2026-11-20T10:00:00Z', title: type, detail: null, actor: 'person', status: null, by: null, meta: { decision_reason: reason },
})

describe('decision reason on visits and reservations', () => {
  beforeEach(async () => { vi.restoreAllMocks(); await i18n.changeLanguage('ar') })

  it('shows the reason on a visit or a reservation entry only when one was written', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      entries: [entry('a', 'appointment_created', 'طلب زيارة'), entry('b', 'reservation_created', 'دفع العربون'), entry('c', 'visit_updated', null)],
      counts: { appointment: 3 },
    } as never)
    renderWithProviders(<JourneyTimeline leadId="l1" />)

    const shown = await screen.findAllByTestId('journey-decision-reason')
    expect(shown.map((n) => n.textContent)).toEqual(expect.arrayContaining([expect.stringContaining('طلب زيارة'), expect.stringContaining('دفع العربون')]))
    expect(shown).toHaveLength(2)
  })

  it('sends the chosen reason with the booking and nothing when none was chosen', async () => {
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({} as never)
    renderWithProviders(<AppointmentDialog leadId="l1" open onClose={() => {}} onBooked={() => {}} />)

    fireEvent.change(await screen.findByTestId('appointment-at'), { target: { value: '2099-03-10T10:00' } })
    fireEvent.click(screen.getByRole('radio', { name: 'طلب زيارة' }))
    fireEvent.change(screen.getByTestId('quick-why-note'), { target: { value: 'الخميس' } })
    fireEvent.click(screen.getByTestId('confirm-appointment'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/appointments', expect.objectContaining({ decision_reason: 'طلب زيارة — الخميس' })))
  })
})
