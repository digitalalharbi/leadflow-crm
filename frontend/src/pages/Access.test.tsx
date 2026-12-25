import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { AccessPage } from './Access'
import type { AccessState } from '@/features/access'

const put = vi.fn().mockResolvedValue({ count: 1 })

const state: AccessState = {
  roles: [{ key: 'agent', id: 'r1', name: 'مندوب', description: null, system: false, base_role: 'sales', scoped: false, external: false, enforced: true, locked: false, base_grants: {}, grants: { leads: ['view'] }, elements: [], users_count: 2 }],
  resources: ['leads', 'revenue'],
  actions: ['view', 'edit'],
  view_only: [],
  kinds: ['chart'],
  elements: [{ key: 'dash.funnel', kind: 'chart', needs: ['leads.view'] }, { key: 'dash.money', kind: 'chart', needs: ['revenue.view'] }],
  workspace: [],
  projects: [],
  users: [],
}

vi.mock('@/features/access', async (orig) => ({
  ...(await orig<typeof import('@/features/access')>()),
  fetchAccess: () => Promise.resolve(state),
  putRules: (...args: unknown[]) => put(...args),
}))
vi.mock('@/features/leads', async (orig) => ({
  ...(await orig<typeof import('@/features/leads')>()),
  fetchAssignableUsers: () => Promise.resolve([]),
}))

describe('AccessPage tabs', () => {
  it('the interface tab is one card per screen part with its three choices as chips, and a part the role cannot reach says so', async () => {
    renderWithProviders(<AccessPage />)
    fireEvent.click(await screen.findByTestId('tab-interface'))
    const card = await screen.findByTestId('element-card-dash.funnel')
    expect(card).toHaveAttribute('data-state', 'default')
    fireEvent.click(screen.getByTestId('element-dash.funnel-hide'))
    expect(screen.getByTestId('element-card-dash.funnel')).toHaveAttribute('data-state', 'hide')
    expect(screen.getByTestId('element-card-dash.money')).toHaveAttribute('data-state', 'missing')
    expect(screen.queryByTestId('element-dash.money-hide')).toBeNull()
    expect(document.querySelector('select, [role="listbox"]')).toBeNull()
  })

  it('a rule is added in three taps in a sheet, shows as a card, flips with chips and saves', async () => {
    renderWithProviders(<AccessPage />)
    fireEvent.click(await screen.findByTestId('tab-overrides'))
    fireEvent.click(await screen.findByTestId('override-add'))
    fireEvent.click(screen.getByTestId('rule-area-leads'))
    fireEvent.click(screen.getByTestId('add-rule-sheet-next'))
    fireEvent.click(screen.getByTestId('rule-part-leads.view'))
    fireEvent.click(screen.getByTestId('add-rule-sheet-next'))
    fireEvent.click(screen.getByTestId('add-rule-sheet-done'))
    expect(await screen.findByTestId('override-rule-0')).toHaveAttribute('data-effect', 'deny')
    fireEvent.click(screen.getByTestId('override-effect-0-allow'))
    expect(screen.getByTestId('override-rule-0')).toHaveAttribute('data-effect', 'allow')
    fireEvent.click(screen.getByTestId('override-save'))
    await waitFor(() => expect(put).toHaveBeenCalledWith(expect.objectContaining({ layer: 'workspace', rules: [{ permission: 'leads.view', effect: 'allow' }] })))
    expect(document.querySelector('select, [role="listbox"]')).toBeNull()
  })
})
