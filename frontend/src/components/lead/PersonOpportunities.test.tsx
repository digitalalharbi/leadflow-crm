import { describe, expect, it, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import { PersonOpportunities } from './PersonOpportunities'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', () => ({ fetchPersonOpportunities: vi.fn() }))
const { fetchPersonOpportunities } = await import('@/features/leads')

describe('PersonOpportunities', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('lists the person\'s other projects, each opening its own lead', async () => {
    vi.mocked(fetchPersonOpportunities).mockResolvedValue([
      { id: 'a', project: 'مشروع أ', project_id: 'p1', status: 'contacted', created_at: '2026-12-01T10:00:00Z' },
      { id: 'b', project: null, project_id: null, status: 'won', created_at: null },
    ])
    renderWithProviders(<PersonOpportunities leadId="x" />)

    await waitFor(() => expect(screen.getAllByTestId('person-opportunity')).toHaveLength(2))
    expect(screen.getAllByTestId('person-opportunity')[0].getAttribute('href')).toBe('/leads/a')
    expect(screen.getByText('مشروع أ')).toBeTruthy()
  })

  it('is absent when the person has no other opportunity', async () => {
    vi.mocked(fetchPersonOpportunities).mockResolvedValue([])
    renderWithProviders(<PersonOpportunities leadId="x" />)

    await waitFor(() => expect(fetchPersonOpportunities).toHaveBeenCalled())
    expect(screen.queryByTestId('person-opportunities')).toBeNull()
  })
})
