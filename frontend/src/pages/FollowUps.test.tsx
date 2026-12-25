import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor, within } from '@testing-library/react'
import { FollowUpsPage } from './FollowUps'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import * as api from '@/lib/api'

const lead = { id: 'l1', full_name: 'سارة', status: 'new', phone: '0551112222', whatsapp: '966551112222', temperature: 'hot' }
const row = (over: Record<string, unknown> = {}) => ({ id: 'f1', due_at: '2026-12-22T08:00:00Z', note: null, status: 'pending', is_overdue: true, lead, ...over })

describe('the follow-ups page', () => {
  beforeEach(async () => {
    vi.restoreAllMocks()
    await i18n.changeLanguage('ar')
    vi.spyOn(api, 'apiGetPaginated').mockImplementation(((url: string) =>
      Promise.resolve(url.endsWith('/counts') ? { data: { overdue: 1643, today: 0, upcoming: 0 }, meta: undefined } : { data: [row(), row({ id: 'f2', lead: { id: 'l2', full_name: null, status: 'new', phone: null, whatsapp: null, temperature: null } })], meta: undefined })) as never)
  })

  it('finishes a call through the endpoint it already has, after the confirm step', async () => {
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue(null as never)
    renderWithProviders(<FollowUpsPage />)

    const first = (await screen.findAllByTestId('follow-up-row'))[0]
    fireEvent.click(within(first).getByTestId('complete-follow-up'))
    fireEvent.click(await screen.findByRole('button', { name: i18n.t('common.confirm') }))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/follow-ups/f1/complete', expect.any(Object)))
  })

  it('puts a call off with a reason: the time first, then why, one chip each, nothing sent before the second', async () => {
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue(null as never)
    renderWithProviders(<FollowUpsPage />)

    const first = (await screen.findAllByTestId('follow-up-row'))[0]
    fireEvent.click(within(first).getByTestId('postpone-follow-up'))
    fireEvent.click(within(first).getByTestId('postpone-times-tomorrow'))
    expect(patch).not.toHaveBeenCalled()
    fireEvent.click(within(first).getByTestId('postpone-reasons-no_answer'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/follow-ups/f1', { due_at: expect.any(String), reason: 'no_answer' }))
  })

  it('puts a whole late page off in three taps: the bar, a time, a reason; nothing is sent before the reason', async () => {
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ moved: 2, skipped: 0 } as never)
    renderWithProviders(<FollowUpsPage />, { route: '/follow-ups?bucket=overdue' })

    await screen.findAllByTestId('follow-up-row')
    fireEvent.click(await screen.findByTestId('bulk-open'))
    fireEvent.click(screen.getByTestId('bulk-times-week'))
    expect(post).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('bulk-reasons-busy'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/follow-ups/bulk-postpone', { ids: ['f1', 'f2'], due_at: expect.any(String), reason: 'busy' }))
  })

  it('draws a call whose lead has no name or phone without a raw null, and keeps the true late count', async () => {
    renderWithProviders(<FollowUpsPage />)

    const rows = await screen.findAllByTestId('follow-up-row')
    expect(rows[1].textContent).not.toMatch(/null|undefined|NaN/)
    expect(screen.getByTestId('follow-up-bucket-overdue').textContent?.replace(/[,٬\s]/g, '')).toContain('1643')
  })
})
