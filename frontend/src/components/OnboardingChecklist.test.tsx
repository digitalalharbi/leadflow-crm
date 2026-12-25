import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { OnboardingChecklist } from './OnboardingChecklist'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

const { fetchSetupChecklist } = vi.hoisted(() => ({ fetchSetupChecklist: vi.fn(() => Promise.resolve({ complete: true, steps: [] })) }))
vi.mock('@/features/onboarding', async (orig) => ({ ...(await orig<typeof import('@/features/onboarding')>()), fetchSetupChecklist }))

const mount = () => render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><OnboardingChecklist /></MemoryRouter></QueryClientProvider>)

/** The server answers this route to whoever may read settings and the whole workspace; the screen asks for exactly that. */
describe('onboarding checklist call follows the server permission', () => {
  beforeEach(() => fetchSetupChecklist.mockClear())

  it('a manager without settings.view never sends the call (the server would refuse it with 403)', () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view', 'dashboard.view'] } as unknown as User })
    mount()
    expect(fetchSetupChecklist).not.toHaveBeenCalled()
  })

  it('a manager who may read settings does send it', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view', 'settings.view'] } as unknown as User })
    mount()
    await vi.waitFor(() => expect(fetchSetupChecklist).toHaveBeenCalledTimes(1))
  })
})
