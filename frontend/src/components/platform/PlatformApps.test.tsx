import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { PlatformApps } from './PlatformApps'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'
import type { ProviderApp } from '@/features/platformApps'

const empty = { total: 0, connected: 0, reconnect: 0, error: 0, workspaces: [] }

const META: ProviderApp = {
  provider: 'meta', mark: 'meta', group: 'meta', per_workspace: false, testable: true, ready: true, missing: [],
  keys: [
    { key: 'meta.app_id', type: 'text', source: 'console', configured: true, mask: '••••7890', value: null, required: true },
    { key: 'meta.app_secret', type: 'secret', source: 'console', configured: true, mask: null, value: null, required: true },
    { key: 'meta.verify_token', type: 'secret', source: 'unset', configured: false, mask: null, value: null, required: false },
  ],
  addresses: { redirect: ['https://crm.example.test/oauth/meta/callback'], webhook: ['https://crm.example.test/api/v1/integrations/meta/webhook'] },
  checklist: [{ kind: 'app', key: 'meta_app', verify: false }, { kind: 'lifetime', key: 'meta_token', verify: true }],
  owner_actions: ['meta_create', 'meta_review_submit'],
  last_check: { code: 'rejected', at: '2026-12-20T10:00:00Z' },
  capabilities: null,
  workspaces: { total: 2, connected: 1, reconnect: 1, error: 0, workspaces: [{ name: 'Alpha Realty', state: 'reconnect', at: null }, { name: 'Beta Realty', state: 'connected', at: null }] },
}

const X: ProviderApp = {
  provider: 'x', mark: 'x', group: null, per_workspace: true, testable: false, ready: false, missing: [], keys: [], addresses: {},
  checklist: [{ kind: 'access', key: 'x_devaccount', verify: false }], owner_actions: [], last_check: null, capabilities: null, workspaces: empty,
}

describe('the provider app screens', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('ar')
  })
  beforeEach(() => vi.restoreAllMocks())

  it('shows the checklist with a verify chip, the addresses, the masked id, and the workspaces in trouble', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META, X] })
    renderWithProviders(<PlatformApps />)

    expect(await screen.findByTestId('app-screen-meta')).toBeInTheDocument()
    expect(screen.getByTestId('line-meta_app')).toBeInTheDocument()
    expect(screen.getByTestId('line-meta_token')).toContainElement(screen.getByTestId('verify-chip'))
    expect(screen.getByTestId('addresses-webhook')).toHaveTextContent('/api/v1/integrations/meta/webhook')

    // The id is only its mask, the secret only a dotted placeholder: neither is ever filled in.
    const id = screen.getByTestId('setting-input-meta_app_id')
    expect(id).toHaveValue('')
    expect(id).toHaveAttribute('placeholder', '••••7890')
    expect(screen.getByTestId('setting-input-meta_app_secret')).toHaveAttribute('placeholder', '••••••••')

    expect(screen.getAllByTestId('app-workspace')[0]).toHaveTextContent('Alpha Realty')
    expect(screen.getByTestId('app-last-check')).toHaveTextContent('رفضتها المنصة')
  })

  it('tests only saved keys, and sends only what changed', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META] })
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ result: { code: 'accepted' }, providers: [{ ...META, last_check: { code: 'accepted', at: '2026-12-20T10:01:00Z' } }] })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-test'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/super-admin/oauth-apps/meta/test'))
    expect(await screen.findByText('قبلتها المنصة', { selector: '[data-testid="app-last-check"]' })).toBeInTheDocument()

    // An unsaved draft would be testing keys the server does not have yet.
    fireEvent.change(screen.getByTestId('setting-input-meta_verify_token'), { target: { value: 'a-new-token' } })
    expect(screen.getByTestId('app-test')).toBeDisabled()
    fireEvent.click(screen.getByTestId('settings-save'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'meta.verify_token': 'a-new-token' } }))
  })

  it('shows X as keys held by each workspace: nothing to enter, nothing to test', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META, X] })
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-tile-x'))
    expect(await screen.findByTestId('app-screen-x')).toBeInTheDocument()
    expect(screen.queryByTestId('app-keys')).not.toBeInTheDocument()
    expect(screen.queryByTestId('app-test')).not.toBeInTheDocument()
    expect(screen.getByTestId('line-x_devaccount')).toBeInTheDocument()
  })
})
