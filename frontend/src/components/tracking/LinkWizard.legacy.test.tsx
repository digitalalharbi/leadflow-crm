import { describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { renderWithProviders } from '@/test/utils'
import { LinkWizard } from './LinkWizard'

// A workspace that has been here since before campaigns, ads and creatives were listed: the option lists come back
// partial or null, a form has no fields, a destination has no project, a project has no properties.
vi.mock('@/features/leads', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/leads')>()),
  fetchProjects: () => Promise.resolve([{ id: 'p1', name: 'الياسمين' }]),
  projectListQuery: { queryKey: ['projects', 'list'], queryFn: () => Promise.resolve([{ id: 'p1', name: 'الياسمين' }]), staleTime: 60_000 },
}))
vi.mock('@/features/properties', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/properties')>()),
  fetchProjectProperties: () => Promise.resolve({ properties: null, summary: null }),
}))
vi.mock('@/features/tracking', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/tracking')>()),
  fetchAttributionOptions: () => Promise.resolve({ campaigns: [{ id: 'c1', name: null }], ads: null, platforms: [] }),
  createLink: vi.fn(),
  approveHost: vi.fn(),
}))
vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchForms: () => Promise.resolve([{ id: 'f1', name: 'نموذج قديم', status: 'published', fields: null, steps: null }]),
  fetchDestinations: () => Promise.resolve([{ id: 'd1', name: 'قديم', is_enabled: true, readiness: 'ready', project: null }]),
}))

describe('the link builder on an older workspace', () => {
  it('walks to the destination with null option lists and unnamed campaigns, and never prints NaN or null', async () => {
    const user = userEvent.setup()
    renderWithProviders(<LinkWizard open onClose={vi.fn()} onAnalytics={vi.fn()} onQr={vi.fn()} />)

    await screen.findByTestId('wizard-step-project')
    await waitFor(() => expect(screen.getByTestId('wizard-project-p1')).toBeInTheDocument())
    await user.click(screen.getByTestId('wizard-project-p1'))
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-channel-meta'))
    await user.click(screen.getByTestId('wizard-next'))

    expect(await screen.findByTestId('dest-form-pick-f1')).toBeInTheDocument()
    const text = document.body.textContent ?? ''
    expect(text).not.toMatch(/NaN|undefined|\bnull\b/)
  })
})
