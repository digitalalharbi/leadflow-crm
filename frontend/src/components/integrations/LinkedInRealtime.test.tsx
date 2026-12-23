import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { LinkedInRealtime } from './LinkedInRealtime'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

describe('LinkedInRealtime', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
  })

  it('offers one press when the platform has the app, and asks once', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ available: true, subscribed_at: null } as never)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ ok: true, subscribed_at: '2026-12-23T10:00:00Z' } as never)
    renderWithProviders(<LinkedInRealtime />)

    expect(await screen.findByTestId('linkedin-realtime-state')).toHaveAttribute('data-state', 'off')
    fireEvent.click(screen.getByTestId('linkedin-realtime-subscribe'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/ad-connections/linkedin/lead-notifications'))
  })

  it('says it is waiting for the platform, with no button, when the app is not set up', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ available: false, subscribed_at: null } as never)
    renderWithProviders(<LinkedInRealtime />)

    expect(await screen.findByTestId('linkedin-realtime-state')).toHaveAttribute('data-state', 'unavailable')
    expect(screen.queryByTestId('linkedin-realtime-subscribe')).toBeNull()
  })
})
