import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import { PersonReservations } from './PersonReservations'

vi.mock('@/features/leads', () => ({
  fetchLeadReservations: vi.fn().mockResolvedValue([
    { id: 'r1', status: 'pending', expires_at: null, amount: null, project: { id: 'p', name: 'برج' }, property: { id: 'u', title: 'شقة 12' } },
    { id: 'r2', status: 'converted', expires_at: null, amount: null, project: null, property: null },
  ]),
}))

describe('PersonReservations', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows one row per reservation and a header number equal to them', async () => {
    renderWithProviders(<PersonReservations leadId="l1" />)
    expect(await screen.findAllByTestId('person-reservation')).toHaveLength(2)
    expect(screen.getByTestId('person-reservations').textContent).toContain('2')
  })
})
