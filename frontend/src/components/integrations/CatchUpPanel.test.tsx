import { describe, expect, it, vi, beforeEach } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { CatchUpPanel } from './CatchUpPanel'
import { canResume, sinceDate, type Catchup, type CatchupList } from '@/features/catchups'

const api = vi.hoisted(() => ({ apiGet: vi.fn(), apiPost: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: api.apiGet, apiPost: api.apiPost }))

const catchup = (over: Partial<Catchup> = {}): Catchup => ({
  id: 'c1', status: 'running', since: '2026-11-24', checkpoint_at: '2026-12-10T10:00:00Z', fetched: 200, processed: 50, progress: 25,
  created: 12, duplicates: 0, skipped: 3, failed: 1, attempts: 1, before: { events: 40, leads: 38 }, after: null, new_leads: null,
  error: null, started_at: '2026-12-24T10:00:00Z', finished_at: null, ...over,
})

function renderPanel(list: CatchupList) {
  api.apiGet.mockResolvedValue(list)
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={client}>
      <CatchUpPanel integrationId="int-1" provider="tiktok" />
    </QueryClientProvider>,
  )
}

describe('CatchUpPanel', () => {
  beforeEach(() => vi.clearAllMocks())

  it('asks nothing until it is opened', () => {
    renderPanel({ supported: true, max_days: 730, catchups: [] })
    expect(api.apiGet).not.toHaveBeenCalled()
  })

  it('starts a catch-up from the chosen span chip, as a calendar date', async () => {
    api.apiPost.mockResolvedValue(catchup({ status: 'queued', attempts: 0 }))
    renderPanel({ supported: true, max_days: 730, catchups: [] })
    fireEvent.click(screen.getByTestId('catchup-toggle-tiktok'))
    await screen.findByTestId('catchup-empty')

    fireEvent.click(screen.getByTestId('catchup-span-tiktok-90'))
    fireEvent.click(screen.getByTestId('catchup-start-tiktok'))

    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/integrations/int-1/catch-ups', { since: sinceDate(90) }))
  })

  it('shows place reached and the people before and after, and disables start while one runs', async () => {
    renderPanel({ supported: true, max_days: 730, catchups: [catchup()] })
    fireEvent.click(screen.getByTestId('catchup-toggle-tiktok'))

    expect(await screen.findByTestId('catchup-progress')).toHaveAttribute('data-status', 'running')
    expect(screen.getByTestId('catchup-bar')).toHaveAttribute('aria-valuenow', '25')
    expect(screen.getByTestId('catchup-people')).toHaveTextContent('38')
    expect(screen.getByTestId('catchup-people')).toHaveTextContent('—')
    expect(screen.getByTestId('catchup-start-tiktok')).toBeDisabled()
    expect(screen.queryByTestId('catchup-resume')).toBeNull()
  })

  it('offers a resume for a stopped one, with the real reason, and posts to its own address', async () => {
    api.apiPost.mockResolvedValue(catchup({ status: 'queued' }))
    renderPanel({ supported: true, max_days: 730, catchups: [catchup({ status: 'failed', error: 'token_refused' })] })
    fireEvent.click(screen.getByTestId('catchup-toggle-tiktok'))

    expect(await screen.findByTestId('catchup-reason')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('catchup-resume'))
    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/integrations/int-1/catch-ups/c1/resume'))
  })

  it('says a finished one added people, with the before and after', async () => {
    renderPanel({ supported: true, max_days: 730, catchups: [catchup({ status: 'done', progress: 100, after: { events: 55, leads: 50 }, new_leads: 12 })] })
    fireEvent.click(screen.getByTestId('catchup-toggle-tiktok'))

    expect(await screen.findByTestId('catchup-people')).toHaveTextContent('+12')
    expect(screen.getByTestId('catchup-bar')).toHaveAttribute('aria-valuenow', '100')
  })

  it('says so, with no controls, for a source that cannot be read by date', async () => {
    renderPanel({ supported: false, max_days: 730, catchups: [] })
    fireEvent.click(screen.getByTestId('catchup-toggle-tiktok'))

    expect(await screen.findByTestId('catchup-unsupported')).toBeInTheDocument()
    expect(screen.queryByTestId('catchup-start-tiktok')).toBeNull()
  })
})

describe('catch-up helpers', () => {
  it('writes the calendar day and resumes only what stopped', () => {
    expect(sinceDate(30, new Date(2026, 11, 24))).toBe('2026-11-24')
    expect(canResume(catchup({ status: 'failed' }))).toBe(true)
    expect(canResume(catchup({ status: 'stalled' }))).toBe(true)
    expect(canResume(catchup({ status: 'running' }))).toBe(false)
    expect(canResume(catchup({ status: 'done' }))).toBe(false)
  })
})
