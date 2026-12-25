import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { SyncLog } from './SyncLog'

describe('SyncLog', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('merges pulls and arrivals newest first and classifies the failed one', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url === '/integrations/sync-runs'
      ? { runs: [{ id: 1, provider: 'meta', name: null, created: 3, duplicates: 1, failed: 0, error: null, ran_at: '2026-12-25T08:00:00Z' }, { id: 2, provider: 'tiktok', name: null, created: 0, duplicates: 0, failed: 0, error: 'request timed out', ran_at: '2026-12-25T07:00:00Z' }] }
      : {}) as never)
    vi.spyOn(api.http, 'get').mockResolvedValue({ data: { data: [{ id: 'h1', provider: 'generic_webhook', status: 'accepted', error: null, received_at: '2026-12-25T09:00:00Z' }] } } as never)
    renderWithProviders(<SyncLog open onClose={vi.fn()} />)

    const list = await screen.findByTestId('log-list')
    await waitFor(() => expect(list.querySelectorAll('li').length).toBe(3))
    expect(list.querySelectorAll('li')[0].getAttribute('data-kind')).toBe('webhook')
    expect(list.textContent).toContain(i18n.t('icmd.cat.timeout'))

    fireEvent.click(screen.getByTestId('log-category-timeout'))
    expect(screen.getByTestId('log-list').querySelectorAll('li').length).toBe(1)
  })
})
