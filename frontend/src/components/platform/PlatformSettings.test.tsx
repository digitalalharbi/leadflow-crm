import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { PlatformSettings } from './PlatformSettings'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const PAYLOAD = {
  groups: ['marketing', 'mail', 'meta', 'mailbox'],
  settings: [
    { key: 'marketing.workspace', group: 'marketing', type: 'text', source: 'server', configured: true, value: 'mohtam' },
    { key: 'mail.smtp_host', group: 'mail', type: 'text', source: 'console', configured: true, value: 'smtp.example.test' },
    { key: 'mail.smtp_password', group: 'mail', type: 'secret', source: 'console', configured: true, value: null },
    { key: 'mail.reply_to', group: 'mail', type: 'text', source: 'unset', configured: false, value: null },
    { key: 'meta.app_id', group: 'meta', type: 'text', source: 'console', configured: true, value: null, mask: '••••7890' },
  ],
}

describe('the platform settings tab', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('ar')
    // jsdom has no scrollTo; the tab strip centres the selected tab with it.
    Element.prototype.scrollTo = vi.fn()
  })
  beforeEach(() => vi.restoreAllMocks())

  it('leaves the provider apps to their own screens and shows a secret as set without its value', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(PAYLOAD)
    renderWithProviders(<PlatformSettings />)

    expect(await screen.findByTestId('setting-input-marketing_workspace')).toHaveValue('mohtam')
    expect(screen.queryByText('ميتا')).not.toBeInTheDocument()

    fireEvent.click(screen.getByTestId('tab-mail'))
    expect(await screen.findByTestId('setting-input-mail_smtp_host')).toHaveValue('smtp.example.test')
    const secret = screen.getByTestId('setting-input-mail_smtp_password')
    expect(secret).toHaveAttribute('type', 'password')
    expect(secret).toHaveValue('')
    expect(secret).toHaveAttribute('placeholder', '••••••••')
    expect(screen.getByTestId('setting-input-mail_reply_to')).not.toHaveAttribute('placeholder')
  })

  it('sends only what changed, and hands a setting back to the server with null', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(PAYLOAD)
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue(PAYLOAD)
    renderWithProviders(<PlatformSettings />)

    fireEvent.click(await screen.findByTestId('tab-mail'))
    expect(screen.getByTestId('settings-save')).toBeDisabled()

    fireEvent.change(await screen.findByTestId('setting-input-mail_reply_to'), { target: { value: 'reply@example.test' } })
    fireEvent.click(screen.getByTestId('setting-reset-mail_smtp_host'))
    fireEvent.click(screen.getByTestId('settings-save'))
    fireEvent.click(await screen.findByTestId('settings-confirm-done'))

    await waitFor(() => expect(patch).toHaveBeenCalled())
    expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'mail.reply_to': 'reply@example.test', 'mail.smtp_host': null } })
  })
})
