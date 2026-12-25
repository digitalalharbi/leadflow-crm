import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { ApiError } from '@/lib/apiError'
import { CampaignsPanel } from './CampaignsPanel'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

const api = vi.hoisted(() => ({ apiGet: vi.fn(), apiPost: vi.fn() }))
vi.mock('@/lib/api', async (original) => ({ ...(await original<typeof import('@/lib/api')>()), apiGet: api.apiGet, apiPost: api.apiPost }))

const draft = { uuid: 'c1', name: 'عرض الشتاء', status: 'draft', filters: {}, template: { uuid: 't1', name: 'ترحيب' }, audience_count: 7, queued_count: 0, skipped_count: 0, approved_at: null, finished_at: null, created_at: null, delivery: { pending: 0, sent: 0, delivered: 0, read: 0, failed: 0 } }

beforeAll(async () => { await i18n.changeLanguage('ar') })
beforeEach(() => {
  useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view', 'leads.create', 'leads.execute', 'automation.view', 'projects.view'] } as unknown as User })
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

  it('shows a person who may only read the campaigns, with the write buttons off and the reason on them', async () => {
    useAuth.setState({ user: { id: 'u', role: 'marketing_manager', permissions: ['leads.view', 'automation.view'] } as unknown as User })
    mount()

    const approve = await screen.findByTestId('campaign-approve-c1')
    expect(approve).toBeDisabled()
    expect(approve).toHaveAttribute('title', i18n.t('studio.readOnly'))
    expect(screen.getByTestId('campaign-cancel-c1')).toBeDisabled()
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

  it('schedules an approval for the chosen time, never earlier, and sends the count that was seen', async () => {
    mount()

    fireEvent.click(await screen.findByRole('radio', { name: 'بكرة ٩ صباحاً' }))
    fireEvent.click(await screen.findByTestId('campaign-approve-c1'))

    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/message-campaigns/c1/approve', { audience_count: 7, starts_at: expect.stringMatching(/T0[0-9]:00:00\.000Z$|T[0-2][0-9]:00:00\.000Z$/) }))
    const sent = api.apiPost.mock.calls.find((c) => String(c[0]).endsWith('/approve'))?.[1] as { starts_at: string }
    expect(new Date(sent.starts_at).getTime()).toBeGreaterThan(Date.now())
  })

  it('will not approve a picked time that is still empty, and a scheduled campaign can be cancelled', async () => {
    api.apiGet.mockImplementation(async (url: string) => (url === '/message-campaigns'
      ? { campaigns: [draft, { ...draft, uuid: 'c3', status: 'scheduled', scheduled_at: '2030-01-01T06:00:00Z' }] }
      : url === '/projects' ? { projects: [] } : { templates: [{ uuid: 't1', name: 'ترحيب' }] }))
    mount()

    fireEvent.click(await screen.findByRole('radio', { name: 'وقت ثاني' }))
    expect(await screen.findByTestId('campaign-approve-c1')).toBeDisabled()

    fireEvent.click(screen.getByTestId('campaign-cancel-c3'))
    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/message-campaigns/c3/cancel'))
  })

  it('shows opens and clicks as unknown, never zero, while nothing records them', async () => {
    api.apiGet.mockImplementation(async (url: string) => (url === '/message-campaigns'
      ? { campaigns: [{ ...draft, uuid: 'c2', status: 'done', queued_count: 5, engagement: { tracked: false, opened: null, clicked: null } }] }
      : url === '/projects' ? { projects: [] } : { templates: [{ uuid: 't1', name: 'ترحيب' }] }))
    mount()

    expect(await screen.findByTestId('campaign-engagement-c2-opened')).toHaveTextContent('—')
    expect(screen.getByTestId('campaign-engagement-c2-clicked')).toHaveTextContent('—')
  })

  it('says plainly that the role is refused, with no retry that cannot help', async () => {
    api.apiGet.mockImplementation(async (url: string) => {
      if (url === '/message-campaigns') throw new ApiError('forbidden', 403)
      return url === '/projects' ? { projects: [] } : { templates: [] }
    })
    mount()

    expect(await screen.findByText('ما عندك صلاحية للقيام بهذا الإجراء.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: i18n.t('common.retry') })).toBeNull()
  })

  it('opens the delivery report of a finished campaign and resends to the failed only as a draft that still needs approval', async () => {
    const done = { ...draft, uuid: 'c3', status: 'done', queued_count: 5, delivery: { pending: 0, sent: 3, delivered: 1, read: 0, failed: 2 } }
    const report = { total: 5, pending: 0, sent: 5, delivered: 0, read: 0, failed: 2, bounced: 0, failures: [{ group: 'provider_error', kind: 'delivery', actor: 'none', count: 2 }], sources: [{ platform: 'meta', count: 3, failed: 1 }, { platform: 'snapchat', count: 2, failed: 1 }], resendable: 2 }
    api.apiGet.mockImplementation(async (url: string) => (url === '/message-campaigns' ? { campaigns: [done] }
      : url === '/message-campaigns/c3/report' ? { report }
        : url === '/projects' ? { projects: [] } : { templates: [{ uuid: 't1', name: 'ترحيب' }] }))
    mount()

    fireEvent.click(await screen.findByTestId('campaign-report-toggle-c3'))

    expect(await screen.findByTestId('campaign-funnel-c3')).toBeInTheDocument()
    expect(screen.getByTestId('reason-provider_error')).toHaveTextContent('2')
    // Mail reported no delivery or opens: a dash, never a zero.
    expect(screen.getByTestId('funnel-stage-delivered')).toHaveTextContent('—')

    fireEvent.click(screen.getByTestId('campaign-resend-c3'))
    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/message-campaigns/c3/resend-failed'))
    expect(api.apiPost).not.toHaveBeenCalledWith(expect.stringContaining('/approve'), expect.anything())
  })
})
