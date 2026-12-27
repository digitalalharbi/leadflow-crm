import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const who = (n: number) => ({ id: `l${n}`, name: `عميل ${n}`, status: 'new', at: '2026-12-20T10:00:00Z', would: ['send_whatsapp'] })

vi.mock('@/features/automation', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/automation')>()),
  simulateRule: () => Promise.resolve({ simulation: {
    days: 7, mode: 'auto', trigger_events: 3, capped: false, leads_affected: 3,
    messages: { whatsapp: 3, email: 0, files: 0, total: 3, held: {} }, stage_changes: { total: 0, to: {} }, escalations: 0, notifications: 0, other: {},
    qualified: { already: 0, estimated: null, rate_with_message: null, rate_without: null, reason: 'not_enough_history' },
    by_day: [{ date: '2026-12-20', leads: 3, messages: 3 }], examples: [who(1)], lead_list: [who(1), who(2), who(3)], lead_list_capped: false, basis: 'history',
  } }),
}))

import { SimulationPanel } from './SimulationPanel'

describe('SimulationPanel', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('opens the leads behind the count, as many rows as the number says', async () => {
    renderWithProviders(<SimulationPanel ruleId="r1" />)
    await waitFor(() => expect(screen.getByTestId('sim-leads')).toBeInTheDocument())
    expect(screen.queryByTestId('sim-leads-list')).toBeNull()
    fireEvent.click(screen.getByTestId('sim-leads'))
    expect(screen.getAllByTestId('sim-lead')).toHaveLength(3)
    expect(screen.getByTestId('sim-leads')).toHaveTextContent('3')
  })
})
