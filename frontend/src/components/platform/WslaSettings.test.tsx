import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { PlatformSettings } from './PlatformSettings'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const PAYLOAD = {
  groups: ['marketing', 'wsla'],
  settings: [
    { key: 'marketing.workspace', group: 'marketing', type: 'text', source: 'server', configured: true, value: 'mohtam' },
    { key: 'wsla.base_url', group: 'wsla', type: 'text', source: 'server', configured: true, value: 'https://api.wsla.io' },
    { key: 'wsla.timeout', group: 'wsla', type: 'int', source: 'server', configured: true, value: 15 },
    { key: 'wsla.review_status', group: 'wsla', type: 'text', source: 'unset', configured: false, value: null, options: ['submitted', 'approved'] },
    { key: 'wsla.token_policy', group: 'wsla', type: 'text', source: 'server', configured: true, value: 'admin', options: ['admin', 'locked'] },
  ],
  wsla: {
    status: 'AWAITING_CREDENTIALS',
    review: null,
    base_url: 'https://api.wsla.io',
    token_policy: 'admin',
    limits: { timeout_seconds: 15, per_lead_per_minute: 10, per_lead_per_minute_from_console: false },
    capabilities: { text: 'yes', signed_webhook: 'no', inbound_webhook: 'conditional' },
    workspaces: { total: 2, connected: 1, error: 1, idle: 0, workspaces: [] },
  },
}

describe('the WSLA group of the platform settings', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('ar')
    Element.prototype.scrollTo = vi.fn()
  })
  beforeEach(() => vi.restoreAllMocks())

  it('states where the provider honestly stands, its capability matrix and its counts, with choices as chips', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(PAYLOAD)
    renderWithProviders(<PlatformSettings />)

    fireEvent.click(await screen.findByTestId('tab-wsla'))

    expect(await screen.findByTestId('wsla-status')).toHaveAttribute('data-status', 'AWAITING_CREDENTIALS')
    expect(screen.getByTestId('wsla-status')).toHaveTextContent('ينتظر المفاتيح')
    expect(screen.getByTestId('wsla-cap-text')).toHaveAttribute('data-state', 'yes')
    expect(screen.getByTestId('wsla-cap-signed_webhook')).toHaveAttribute('data-state', 'no')
    expect(screen.getByTestId('wsla-cap-inbound_webhook')).toHaveAttribute('data-state', 'conditional')
    expect(screen.getByTestId('wsla-ws-connected')).toHaveTextContent('1')
    expect(screen.getByTestId('wsla-ws-error')).toHaveTextContent('1')

    // Choices are chips, never a select.
    expect(document.querySelector('select')).toBeNull()
    expect(screen.getByTestId('setting-options-wsla_token_policy-admin')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByTestId('setting-options-wsla_review_status-approved')).toHaveAttribute('aria-checked', 'false')
  })

  it('saves a chosen policy and approval as plain values', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(PAYLOAD)
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue(PAYLOAD)
    renderWithProviders(<PlatformSettings />)

    fireEvent.click(await screen.findByTestId('tab-wsla'))
    fireEvent.click(await screen.findByTestId('setting-options-wsla_review_status-submitted'))
    fireEvent.click(screen.getByTestId('setting-options-wsla_token_policy-locked'))
    fireEvent.click(screen.getByTestId('settings-save'))
    fireEvent.click(await screen.findByTestId('settings-confirm-done'))

    await waitFor(() => expect(patch).toHaveBeenCalled())
    expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'wsla.review_status': 'submitted', 'wsla.token_policy': 'locked' } })
  })
})
