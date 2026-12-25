import { fireEvent, screen, waitFor } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { apiPatch } from '@/lib/api'
import { QualificationRulesPanel } from './QualificationRulesPanel'

const { rules } = vi.hoisted(() => {
  const off = { enabled: false, mode: 'optional', params: {} }
  const rules = {
  is_enabled: true,
  min_matches: 2,
  reasons: [],
  // An older workspace: most criteria were never configured, one holds a very long city name.
  criteria: {
    reached: { enabled: true, mode: 'required', params: {} },
    replied: off, responded_within: off, budget: off, form_answers: off, source: off,
    city: { enabled: true, mode: 'optional', params: { values: [`${'م'.repeat(80)}`] } },
  },
}
  return { rules }
})

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((path: string) => Promise.resolve(path === '/settings/qualification-rules'
    ? rules
    : [])),
  apiPatch: vi.fn().mockImplementation(() => Promise.resolve(rules)),
}))

describe('qualification rules as cards', () => {
  it('draws one card per criterion with its state, clips a long city and still saves a change', async () => {
    renderWithProviders(<QualificationRulesPanel />)

    expect(await screen.findByTestId('qrule-reached')).toHaveAttribute('data-state', 'required')
    expect(screen.getByTestId('qrule-budget')).toHaveAttribute('data-state', 'off')
    const city = screen.getByTestId('qrule-cities').querySelector('button')
    expect(city?.getAttribute('title')).toHaveLength(80)

    fireEvent.click(screen.getByTestId('qrule-budget-state-optional'))
    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/settings/qualification-rules', { criteria: { budget: { enabled: true, mode: 'optional' } } }))
  })
})

describe('qualification rules from an older record', () => {
  it('reads a criterion missing from the record as switched off instead of failing', async () => {
    const { apiGet } = await import('@/lib/api')
    vi.mocked(apiGet).mockResolvedValueOnce({ is_enabled: false, min_matches: 0, reasons: [], criteria: { reached: { enabled: true, mode: 'required', params: {} } } })
    renderWithProviders(<QualificationRulesPanel />)

    expect(await screen.findByTestId('qrule-reached')).toHaveAttribute('data-state', 'required')
    expect(screen.getByTestId('qrule-budget')).toHaveAttribute('data-state', 'off')
  })
})
