import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { CampaignsPanel } from './CampaignsPanel'

const api = vi.hoisted(() => ({ apiGet: vi.fn(), apiPost: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: api.apiGet, apiPost: api.apiPost }))

const draft = { uuid: 'c1', name: 'عرض الشتاء', status: 'draft', filters: {}, template: { uuid: 't1', name: 'ترحيب' }, audience_count: 7, queued_count: 0, skipped_count: 0, approved_at: null, finished_at: null, created_at: null, delivery: { pending: 0, sent: 0, delivered: 0, read: 0, failed: 0 } }

beforeAll(async () => { await i18n.changeLanguage('ar') })
beforeEach(() => {
  api.apiGet.mockReset(); api.apiPost.mockReset()
  api.apiGet.mockImplementation(async (url: string) => (url === '/message-campaigns' ? { campaigns: [draft] } : url === '/projects' ? { projects: [{ id: 'p1', name: 'أبراج النخيل' }] } : { templates: [{ uuid: 't1', name: 'ترحيب' }] }))
  api.apiPost.mockImplementation(async (url: string) => (url.endsWith('/audience') ? { count: 7, capped: false } : { campaign: { ...draft, status: 'approved' } }))
})

function mount() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><CampaignsPanel /></QueryClientProvider>)
}

describe('email campaigns panel', () => {
  it('shows the audience size and approves exactly the count the person saw', async () => {
    mount()

    expect(await screen.findByTestId('campaign-audience')).toHaveTextContent('7')
    fireEvent.click(await screen.findByTestId('campaign-approve-c1'))

    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/message-campaigns/c1/approve', { audience_count: 7 }))
  })

  it('does not let a campaign be saved before it has a name and a message', async () => {
    mount()

    expect(await screen.findByTestId('campaign-save')).toBeDisabled()
  })

  it('narrows the audience by source and project, and shows what a finished campaign delivered', async () => {
    api.apiGet.mockImplementation(async (url: string) => (url === '/message-campaigns'
      ? { campaigns: [{ ...draft, uuid: 'c2', status: 'done', queued_count: 5, delivery: { pending: 0, sent: 3, delivered: 1, read: 0, failed: 1 } }] }
      : url === '/projects' ? { projects: [{ id: 'p1', name: 'أبراج النخيل' }] } : { templates: [{ uuid: 't1', name: 'ترحيب' }] }))
    mount()

    fireEvent.click(await screen.findByTestId('campaign-platform-snapchat'))
    fireEvent.click(await screen.findByTestId('campaign-project-p1'))

    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/message-campaigns/audience', { filters: { statuses: [], platforms: ['snapchat'], project_uuids: ['p1'] } }))
    expect(await screen.findByTestId('campaign-delivery-c2-failed')).toHaveTextContent('1')
    expect(screen.getByTestId('campaign-delivery-c2-sent')).toHaveTextContent('3')
  })
})
