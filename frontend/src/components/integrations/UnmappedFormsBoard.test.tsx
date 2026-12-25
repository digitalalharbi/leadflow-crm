import { fireEvent, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/stores/auth'
import { renderWithProviders } from '@/test/utils'
import type { User } from '@/types/api'
import { UnmappedFormsBoard } from './UnmappedFormsBoard'

const queue = { total: 1, leads: 5, forms: [{ provider: 'meta', form_ref: 'F9', form_name: 'نموذج الفلل', leads: 5, leads_without_project: 5, last_seen_at: null }] }
let answer: unknown = queue

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: vi.fn((url: string) => Promise.resolve(url.includes('unmapped-forms') ? answer : url.includes('lead-sources/forms') ? { supported: false, error: 'not_connected', forms: [] } : url === '/projects' ? { projects: [{ id: 'p1', name: 'رواق' }] } : { supported: false, error: 'not_connected', forms: [] })),
  apiPost: vi.fn().mockResolvedValue({ sample_from: 'none', project: { id: 'p1', name: 'رواق' }, mapped: [], unmapped_questions: [], suggested_mapping: {}, identity: { phone: false, email: false }, accepted: null, consent: { question: null, mapped: false }, phone_normalised: null, matches_existing: null }),
}))

describe('Forms waiting to be tied to a project', () => {
  beforeEach(() => {
    answer = queue
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['tracking.view', 'tracking.edit', 'projects.view', 'leads.view'] } as unknown as User })
  })

  it('lists each waiting form with its leads, and choosing a project opens the connector for that form', async () => {
    renderWithProviders(<UnmappedFormsBoard />)

    expect(await screen.findAllByTestId('unmapped-form')).toHaveLength(1)
    fireEvent.click(screen.getByTestId('unmapped-connect'))
    fireEvent.click(await screen.findByTestId('unmapped-project-p1'))

    expect(await screen.findByTestId('connect-form')).toBeInTheDocument()
    await waitFor(() => expect((screen.getByTestId('platform-form-id') as HTMLInputElement).value).toBe('F9'))
  })

  it('shows nothing when no form is waiting, and no action to someone who cannot edit', async () => {
    answer = { total: 0, leads: 0, forms: [] }
    const { container } = renderWithProviders(<UnmappedFormsBoard />)
    await waitFor(() => expect(container.querySelector('[data-testid="unmapped-forms"]')).toBeNull())
  })

  it('a reader sees the queue but not the button', async () => {
    useAuth.setState({ user: { id: 'u', role: 'sales_manager', permissions: ['tracking.view'] } as unknown as User })
    renderWithProviders(<UnmappedFormsBoard />)

    await screen.findAllByTestId('unmapped-form')
    expect(screen.queryByTestId('unmapped-connect')).toBeNull()
  })
})
