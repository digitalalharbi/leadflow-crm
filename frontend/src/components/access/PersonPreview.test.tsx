import { fireEvent, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { PersonPreview } from './PersonPreview'
import type { AccessState } from '@/features/access'

vi.mock('@/features/leads', () => ({
  fetchAssignableUsers: () => Promise.resolve([{ id: 'u1', name: 'م'.repeat(80), role: 'sales' }, { id: 'u2', name: 'علا', role: undefined }]),
  projectListQuery: { queryKey: ['p'], queryFn: () => Promise.resolve([]) },
}))
vi.mock('@/features/access', async (orig) => ({ ...(await orig<typeof import('@/features/access')>()), fetchEffective: () => Promise.resolve({ role: 'sales', permissions: ['leads.view', 'leads.edit'], hidden_elements: [] }) }))

// A record from before per-person rules existed: no `users` entry for anyone.
const state = { roles: [], resources: ['leads', 'reports'], actions: [], view_only: [], kinds: [], elements: [], workspace: [], projects: [], users: [] } as unknown as AccessState

describe('person preview as a board', () => {
  it('picks a person from a card, shows what they see, and hands over to their rules; no personal rules reads 0 rules, not a crash', async () => {
    const onOverride = vi.fn()
    renderWithProviders(<PersonPreview state={state} onOverride={onOverride} />)

    fireEvent.click(await screen.findByTestId('preview-person-open-u1'))
    expect(await screen.findByTestId('preview-result')).toBeInTheDocument()
    expect(screen.getByTestId('preview-seen-count')).toHaveTextContent('1')
    expect(screen.getByTestId('preview-person-open-u1').getAttribute('title')).toHaveLength(80)
    expect(document.body.textContent).not.toMatch(/NaN|undefined/)

    fireEvent.click(screen.getByTestId('preview-override'))
    expect(onOverride).toHaveBeenCalledWith('u1')
  })
})
