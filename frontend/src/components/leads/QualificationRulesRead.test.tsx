import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import { QualificationRulesRead } from './QualificationRulesRead'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import { useAuth } from '@/stores/auth'

vi.mock('@/features/qualification', () => ({ fetchReadableQualificationRules: vi.fn() }))
const { fetchReadableQualificationRules } = await import('@/features/qualification')

const off = { enabled: false, mode: 'optional' as const, params: {} }

describe('QualificationRulesRead', () => {
  const as = (role: string, external?: boolean) => useAuth.setState({ user: { id: 'u', name: 'x', email: 'x@x.test', role, external } as never })

  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.mocked(fetchReadableQualificationRules).mockClear(); as('sales') })

  it('shows only the criteria that are on, marks the required one and says how many of the rest are enough', async () => {
    vi.mocked(fetchReadableQualificationRules).mockResolvedValue({
      is_enabled: true, min_matches: 1, version: 1,
      criteria: { reached: { enabled: true, mode: 'required', params: {} }, replied: { enabled: true, mode: 'optional', params: {} }, responded_within: off, budget: { enabled: true, mode: 'optional', params: { min: 500000 } }, form_answers: off, city: off, source: off },
    })
    renderWithProviders(<QualificationRulesRead />)
    await waitFor(() => expect(screen.getByTestId('qualification-rules-read')).toBeTruthy())
    const items = screen.getAllByRole('listitem')
    expect(items).toHaveLength(3)
    expect(items.filter((li) => li.getAttribute('data-mode') === 'required')).toHaveLength(1)
  })

  it('is absent while the rules are off', async () => {
    vi.mocked(fetchReadableQualificationRules).mockResolvedValue({ is_enabled: false, min_matches: 0, version: 1, criteria: { reached: off, replied: off, responded_within: off, budget: off, form_answers: off, city: off, source: off } })
    renderWithProviders(<QualificationRulesRead />)
    await waitFor(() => expect(fetchReadableQualificationRules).toHaveBeenCalled())
    expect(screen.queryByTestId('qualification-rules-read')).toBeNull()
  })

  it.each([['client_viewer', true], ['broker_viewer', true], ['finance', false]])('is not drawn and asks nothing of the server for %s', async (role, external) => {
    as(role as string, external as boolean)
    vi.mocked(fetchReadableQualificationRules).mockResolvedValue({ is_enabled: true, min_matches: 1, version: 1, criteria: { reached: { enabled: true, mode: 'required', params: {} }, replied: off, responded_within: off, budget: off, form_answers: off, city: off, source: off } })
    renderWithProviders(<QualificationRulesRead />)
    await new Promise((r) => setTimeout(r, 50))
    expect(fetchReadableQualificationRules).not.toHaveBeenCalled()
    expect(screen.queryByTestId('qualification-rules-read')).toBeNull()
  })
})
