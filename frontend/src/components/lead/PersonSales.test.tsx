import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import { PersonSales } from './PersonSales'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', () => ({ fetchPersonSales: vi.fn() }))
const { fetchPersonSales } = await import('@/features/leads')

describe('PersonSales', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('lists each sale and the header number equals the rows', async () => {
    vi.mocked(fetchPersonSales).mockResolvedValue([
      { id: 'a', project: 'مشروع أ', amount: 900000, won_at: '2026-12-01T10:00:00Z', owner: 'سعد' },
      { id: 'b', project: null, amount: null, won_at: null, owner: null },
    ])
    renderWithProviders(<PersonSales leadId="x" />)
    await waitFor(() => expect(screen.getAllByTestId('person-sale')).toHaveLength(2))
    expect(screen.getByTestId('person-sales').textContent).toContain('2')
  })

  it('is absent without sales', async () => {
    vi.mocked(fetchPersonSales).mockResolvedValue([])
    renderWithProviders(<PersonSales leadId="x" />)
    await waitFor(() => expect(fetchPersonSales).toHaveBeenCalled())
    expect(screen.queryByTestId('person-sales')).toBeNull()
  })
})
