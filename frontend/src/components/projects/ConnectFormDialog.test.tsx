import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { apiPost } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { ConnectFormDialog } from './ConnectFormDialog'

const forms = {
  supported: true, error: null,
  forms: [
    { form_ref: 'F1', form_name: 'نموذج الفلل', account: 'Main', origin: 'both', platform_status: 'ACTIVE', state: 'unmapped', mapping_id: null, leads: 4, leads_without_project: 3, last_seen_at: null },
    { form_ref: 'F2', form_name: 'محجوز', account: null, origin: 'approved', platform_status: null, state: 'mapped_elsewhere', mapping_id: null, leads: 0, leads_without_project: 0, last_seen_at: null },
  ],
}
const seed = { sample_from: 'stored', project: { id: 'p', name: 'رواق' }, mapped: [], unmapped_questions: ['full_name', 'phone_number', 'city'], suggested_mapping: { full_name: 'full_name', phone_number: 'phone', city: 'city' }, identity: { phone: false, email: false }, accepted: false, consent: { question: null, mapped: false }, phone_normalised: null, matches_existing: null }

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: vi.fn(() => Promise.resolve(forms)),
  apiPost: vi.fn((url: string) => Promise.resolve(url.endsWith('/preview') ? seed : { mapping: { id: 'x' }, adopted: 3 })),
}))

describe('Connect a platform form', () => {
  beforeEach(() => vi.clearAllMocks())

  it('chooses the form from the list, takes the questions already seen, and saves the mapping with the earlier leads', async () => {
    renderWithProviders(<ConnectFormDialog projectId="p" onClose={() => {}} />)

    fireEvent.click(await screen.findByTestId('form-choice-F1'))
    await waitFor(() => expect(screen.getAllByTestId('map-row')).toHaveLength(3))
    expect(screen.getByTestId('adopt-existing')).toHaveAttribute('aria-pressed', 'true')
    await waitFor(() => expect(screen.getByTestId('platform-activate')).not.toBeDisabled())

    fireEvent.click(screen.getByTestId('platform-activate'))

    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/projects/p/lead-sources/mappings', expect.objectContaining({
      provider: 'meta', form_ref: 'F1', form_name: 'نموذج الفلل', adopt_existing: true, field_mapping: { full_name: 'full_name', phone_number: 'phone', city: 'city' },
    })))
  })

  it('will not save a form another project already holds', async () => {
    renderWithProviders(<ConnectFormDialog projectId="p" onClose={() => {}} />)
    fireEvent.click(await screen.findByTestId('form-choice-F2'))

    expect(await screen.findByTestId('form-taken')).toBeInTheDocument()
    expect(screen.getByTestId('platform-activate')).toBeDisabled()
  })

  it('refuses a mapping that carries neither phone nor email', async () => {
    renderWithProviders(<ConnectFormDialog projectId="p" onClose={() => {}} />)
    fireEvent.click(await screen.findByTestId('form-choice-F1'))
    const rows = await screen.findAllByTestId('map-row')
    expect(screen.queryByTestId('no-identity')).toBeNull()

    fireEvent.click(within(rows[1]).getByTestId('map-target-default'))

    expect(await screen.findByTestId('no-identity')).toBeInTheDocument()
    expect(screen.getByTestId('platform-activate')).toBeDisabled()
  })

  it('tries a typed sample and shows the verdict without saving anything', async () => {
    vi.mocked(apiPost).mockImplementation(((url: string, body: unknown) => Promise.resolve(url.endsWith('/preview')
      ? ((body as { sample?: unknown }).sample ? { ...seed, sample_from: 'provided', accepted: true, phone_normalised: '+966557000007', matches_existing: true } : seed)
      : { mapping: { id: 'x' }, adopted: 0 })) as never)
    renderWithProviders(<ConnectFormDialog projectId="p" onClose={() => {}} />)
    fireEvent.click(await screen.findByTestId('form-choice-F1'))
    const rows = await screen.findAllByTestId('map-row')
    fireEvent.change(within(rows[1]).getByTestId('map-sample'), { target: { value: '0557000007' } })
    fireEvent.click(screen.getByTestId('test-mapping'))

    const verdict = await screen.findByTestId('test-result')
    expect(verdict).toHaveAttribute('data-accepted', 'true')
    expect(verdict).toHaveTextContent('+966557000007')
    expect(apiPost).not.toHaveBeenCalledWith('/projects/p/lead-sources/mappings', expect.anything())
  })
})
