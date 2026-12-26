import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'

vi.mock('@/lib/api', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/lib/api')>()),
  apiGet: () => Promise.resolve({ kpis: [{ key: 'overdue', label: 'متابعة متأخرة', formula: 'مفتوح وموعد متابعته فات', source: 'LeadCounters::overdue', href: '/leads?view=overdue', count: 3 }] }),
}))

import { ActionCards } from './DecisionBoards'

describe('a card shows its definition as an icon with a tooltip', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    // The registry is read only by a role that holds analytics (the server refuses it otherwise).
    useAuth.setState({ user: { id: 'u', role: 'manager', name: 'M', permissions: ['leads.view', 'analytics.view'] } as never })
  })

  it('carries the registry formula as the tooltip and still opens the list; a figure without a definition has no icon', async () => {
    renderWithProviders(<ActionCards inventory={{ overdue: 3, unassigned: 2 }} />)
    expect(await screen.findByTestId('decision-action-overdue-def')).toBeInTheDocument()
    expect(screen.getByTestId('decision-action-overdue')).toHaveAttribute('title', 'مفتوح وموعد متابعته فات')
    expect(screen.getByTestId('decision-action-overdue')).toHaveAttribute('href', '/leads?view=overdue')
    expect(screen.queryByTestId('decision-action-unassigned-def')).toBeNull()
  })
})
