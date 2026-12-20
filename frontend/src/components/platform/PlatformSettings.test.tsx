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
  it('shows what an app still lacks, tests only saved keys, and never prints a value', async () => {
    const apps = { meta: { required: ['meta.app_id', 'meta.app_secret'], missing: [], ready: true, last_check: { code: 'rejected', at: '2026-12-20T10:00:00Z' }, capabilities: {} } }
    vi.spyOn(api, 'apiGet').mockResolvedValue({ ...PAYLOAD, apps })
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ result: { code: 'accepted' }, apps: { meta: { ...apps.meta, last_check: { code: 'accepted', at: '2026-12-20T10:01:00Z' } } } })
    renderWithProviders(<PlatformSettings />)

    fireEvent.click(await screen.findByText('ميتا'))
    expect(await screen.findByTestId('app-last-check')).toHaveTextContent('رفضتها المنصة')
    fireEvent.click(screen.getByTestId('app-test'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/super-admin/settings/meta/test'))
    expect(await screen.findByText('قبلتها المنصة', { selector: '[data-testid="app-last-check"]' })).toBeInTheDocument()

    // An unsaved draft would be testing keys the server does not have.
    fireEvent.change(screen.getByTestId('setting-input-meta_verify_token'), { target: { value: 'new' } })
    expect(screen.getByTestId('app-test')).toBeDisabled()
  })
})
