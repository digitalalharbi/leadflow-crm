import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { Route, Routes } from 'react-router-dom'
import { NotificationsPage } from './Notifications'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'

const row = (id: string, over: Record<string, unknown> = {}, read = false) => ({
  id, type: 'important', category: 'hot_lead', read_at: read ? '2026-12-23T08:00:00Z' : null, created_at: '2026-12-23T07:00:00Z',
  data: { kind: 'hot_lead', severity: 'critical', title: `عنوان ${id}`, body: 'نص', lead_id: 'lead-1', ...over },
})

const page = (rows: unknown[], hasMore = false) => ({
  notifications: rows, unread_count: 2,
  meta: { page: 1, per_page: 20, total: rows.length, has_more: hasMore },
  counts: { severity: { critical: 1 }, category: { hot_lead: 1 } },
})

function show() {
  renderWithProviders(
    <Routes>
      <Route path="/" element={<NotificationsPage />} />
      <Route path="/leads/:id" element={<p>lead page</p>} />
    </Routes>,
  )
}

describe('the notification centre', () => {
  beforeEach(() => vi.restoreAllMocks())

  it('lists, filters on the server, opens the lead and marks it read', async () => {
    const get = vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url === '/notifications' ? page([row('a'), row('b', { lead_id: undefined, link: '/follow-ups' }, true)]) : { snooze_until: null }) as never)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue(null as never)
    show()

    expect(await screen.findAllByTestId('notification-row')).toHaveLength(2)

    fireEvent.click(screen.getByTestId('notifications-filter-severity-critical'))
    await waitFor(() => expect(get).toHaveBeenCalledWith('/notifications', expect.objectContaining({ severity: 'critical', page: 1 })))
    fireEvent.click(screen.getByTestId('notifications-filter-read-unread'))
    await waitFor(() => expect(get).toHaveBeenCalledWith('/notifications', expect.objectContaining({ read: 'unread', severity: 'critical' })))

    fireEvent.click(screen.getAllByTestId('notification-open')[0])
    await waitFor(() => expect(post).toHaveBeenCalledWith('/notifications/a/read'))
    expect(await screen.findByText('lead page')).toBeInTheDocument()
  })

  it('marks a read one unread, and "read all" carries the filter on screen', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url === '/notifications' ? page([row('b', {}, true)]) : { snooze_until: null }) as never)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue(null as never)
    show()

    fireEvent.click(await screen.findByTestId('notification-mark-unread'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/notifications/b/unread'))

    fireEvent.click(screen.getByTestId('notifications-filter-category-hot_lead'))
    fireEvent.click(await screen.findByTestId('notifications-read-all'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/notifications/read-all', { category: 'hot_lead' }))
  })

  it('says why it is empty and offers a way out of the filters', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url === '/notifications' ? page([]) : { snooze_until: null }) as never)
    show()

    expect(await screen.findByText(/ما وصلك شي للحين|Nothing has reached you yet/)).toBeInTheDocument()
    fireEvent.change(screen.getByTestId('notifications-search'), { target: { value: 'x' } })
    fireEvent.click(await screen.findByTestId('notifications-clear'))
    await waitFor(() => expect((screen.getByTestId('notifications-search') as HTMLInputElement).value).toBe(''))
  })

  it('shows the pause and resumes it', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url === '/notifications' ? page([row('a')]) : { snooze_until: new Date(Date.now() + 3_600_000).toISOString(), alerts: {}, digests: {}, categories: [], modes: [], digest_kinds: [] }) as never)
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({ snooze_until: null } as never)
    show()

    fireEvent.click(await screen.findByTestId('notifications-resume'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/auth/notification-preferences', { snooze: 'off' }))
  })
})
