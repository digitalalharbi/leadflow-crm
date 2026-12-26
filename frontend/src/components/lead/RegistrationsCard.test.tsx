import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { RegistrationsCard } from './RegistrationsCard'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', async (original) => ({ ...(await original<typeof import('@/features/leads')>()), fetchLeadRegistrations: vi.fn() }))
const { fetchLeadRegistrations } = await import('@/features/leads')

const reg = (campaign: string, at: string, dup = false) => ({ provider: 'meta', form: 'نموذج', campaign, adset: 'مجموعة', ad: 'إعلان', received_at: at, was_duplicate: dup, answers: [{ field: 'budget', value: '800 ألف' }] })

describe('a person who registered more than once', () => {
  it('lists each registration with its own campaign and ad, the oldest as the first', async () => {
    await i18n.changeLanguage('ar')
    vi.mocked(fetchLeadRegistrations).mockResolvedValue([reg('حملة ب', '2026-12-20T10:00:00Z', true), reg('حملة أ', '2026-12-01T10:00:00Z')])
    renderWithProviders(<RegistrationsCard leadId="l1" />)

    const rows = await screen.findAllByTestId('registration')
    expect(rows).toHaveLength(2)
    expect(rows[0]).toHaveTextContent('حملة ب')
    expect(rows[0]).toHaveTextContent('آخر تسجيل')
    expect(rows[1]).toHaveTextContent('أول تسجيل')

    await userEvent.setup().click(rows[1].querySelector('button') as HTMLElement)
    expect(screen.getByTestId('registration-answers')).toHaveTextContent('800')
  })

  it('draws nothing for one registration', async () => {
    vi.mocked(fetchLeadRegistrations).mockResolvedValue([reg('حملة أ', '2026-12-01T10:00:00Z')])
    renderWithProviders(<RegistrationsCard leadId="l1" />)
    await new Promise((r) => setTimeout(r, 30))
    expect(screen.queryByTestId('registrations')).toBeNull()
  })
})
