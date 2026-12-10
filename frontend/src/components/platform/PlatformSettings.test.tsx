import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { PlatformSettings } from './PlatformSettings'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const PAYLOAD = {
  groups: ['marketing', 'meta'],
  settings: [
    { key: 'marketing.workspace', group: 'marketing', type: 'text', source: 'server', configured: true, value: 'mohtam' },
    { key: 'meta.app_id', group: 'meta', type: 'text', source: 'console', configured: true, value: '12345' },
    { key: 'meta.app_secret', group: 'meta', type: 'secret', source: 'console', configured: true, value: null },
    { key: 'meta.verify_token', group: 'meta', type: 'secret', source: 'unset', configured: false, value: null },
  ],
}

describe('the platform settings tab', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('ar')
    // jsdom has no scrollTo; the tab strip centres the selected tab with it.
    Element.prototype.scrollTo = vi.fn()
  })
  beforeEach(() => vi.restoreAllMocks())

  it('shows a secret as set without ever showing its value', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(PAYLOAD)
    renderWithProviders(<PlatformSettings />)

    expect(await screen.findByTestId('setting-input-marketing_workspace')).toHaveValue('mohtam')

    fireEvent.click(screen.getByText('ميتا'))
    expect(await screen.findByTestId('setting-input-meta_app_id')).toHaveValue('12345')
    const secret = screen.getByTestId('setting-input-meta_app_secret')
    expect(secret).toHaveAttribute('type', 'password')
    expect(secret).toHaveValue('')
    expect(secret).toHaveAttribute('placeholder', '••••••••')
    expect(screen.getByTestId('setting-input-meta_verify_token')).not.toHaveAttribute('placeholder')
  })

  it('sends only what changed, and hands a setting back to the server with null', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(PAYLOAD)
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue(PAYLOAD)
    renderWithProviders(<PlatformSettings />)

    fireEvent.click(await screen.findByText('ميتا'))
    expect(screen.getByTestId('settings-save')).toBeDisabled()

    fireEvent.change(await screen.findByTestId('setting-input-meta_verify_token'), { target: { value: 'a-new-token' } })
    fireEvent.click(screen.getByTestId('setting-reset-meta_app_id'))
    fireEvent.click(screen.getByTestId('settings-save'))

    await waitFor(() => expect(patch).toHaveBeenCalled())
    expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'meta.verify_token': 'a-new-token', 'meta.app_id': null } })
  })
})
