import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { AttributionBoard } from './AttributionBoard'

const coverage = (over: Record<string, unknown> = {}) => ({
  days: 30, window_days: 30,
  total: { eligible: 10, evidenced: 6, verified: 4, inferred: 2, unattributed: 4, percent: 60 },
  channels: [{ channel: 'meta', eligible: 10, verified: 4, inferred: 2, unattributed: 4, percent: 60 }],
  campaigns: [{ channel: 'meta', campaign: 'c1', leads: 6, verified: 4, inferred: 2 }],
  reasons: [{ reason: 'no_touch', leads: 4 }], not_evaluated: 0, stages: { opportunity: 3, won: 1 }, ...over,
})

describe('AttributionBoard', () => {
  beforeEach(async () => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['projects.view', 'leads.view', 'leads.export', 'dashboard.view', 'analytics.view', 'automation.view'] } as unknown as User });
    await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('splits confirmed, inferred and unknown, with duplicates from the intake, and draws the outcome stages', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url.includes('coverage') ? coverage() : {}) as never)
    renderWithProviders(<AttributionBoard days={30} projectId={null} duplicates={2} />)

    await waitFor(() => expect(screen.getByTestId('attr-verified').textContent).toContain('4'))
    expect(screen.getByTestId('attr-inferred').textContent).toContain('2')
    expect(screen.getByTestId('attr-unknown').textContent).toContain('4')
    expect(screen.getByTestId('attr-duplicates').textContent).toContain('2')
    expect(screen.getByTestId('attribution-outcome')).toBeTruthy()
    expect(screen.getByTestId('attr-fix')).toBeTruthy()
  })

  it('shows a dash for duplicates the intake could not count, and sends the project to the server', async () => {
    const spy = vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url.includes('coverage') ? coverage({ stages: undefined }) : {}) as never)
    renderWithProviders(<AttributionBoard days={30} projectId="p-1" duplicates={null} />)

    await waitFor(() => expect(screen.getByTestId('attr-duplicates').textContent).toContain('—'))
    expect(screen.queryByTestId('attribution-outcome')).toBeNull()
    expect(spy.mock.calls.some((c) => JSON.stringify(c[1]).includes('p-1'))).toBe(true)
  })
})
