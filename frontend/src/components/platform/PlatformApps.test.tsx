import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { PlatformApps } from './PlatformApps'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'
import type { PlatformService, ProviderApp } from '@/features/platformApps'

const empty = { total: 0, connected: 0, reconnect: 0, error: 0, last_error: null, workspaces: [] }

const META: ProviderApp = {
  provider: 'meta', mark: 'meta', group: 'meta', per_workspace: false, testable: true, ready: true, state: 'awaiting_review', review: { key: 'meta.review_status', value: 'submitted' }, rotations: [{ at: '2026-12-20T10:00:00Z', by: 'Owner', keys: ['meta.app_secret'], reapproved: 0 }], missing: [],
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
  workspaces: { total: 2, connected: 1, reconnect: 1, error: 0, last_error: { text: 'invalid token …', workspace: 'Alpha Realty', at: null }, workspaces: [{ name: 'Alpha Realty', state: 'reconnect', at: null }, { name: 'Beta Realty', state: 'connected', at: null }] },
}

const X: ProviderApp = {
  provider: 'x', mark: 'x', group: 'x', per_workspace: false, testable: false, ready: false, state: 'missing', status: 'AWAITING_CREDENTIALS', review: { key: 'x.review_status', value: null }, rotations: [], missing: ['x.consumer_key', 'x.consumer_secret'],
  keys: [
    { key: 'x.consumer_key', type: 'text', source: 'unset', configured: false, mask: null, value: null, required: true },
    { key: 'x.consumer_secret', type: 'secret', source: 'unset', configured: false, mask: null, value: null, required: true },
  ],
  addresses: { redirect: ['https://crm.example.test/api/v1/oauth/ads/x/callback'] },
  checklist: [{ kind: 'access', key: 'x_devaccount', verify: false }], owner_actions: ['x_create'], last_check: null, capabilities: null, workspaces: empty,
}

const MAIL: PlatformService = {
  service: 'mail', state: 'missing', missing: ['mail.smtp_password'],
  keys: [
    { key: 'mail.smtp_host', type: 'text', source: 'console', configured: true, mask: null, value: 'smtp.example.test', required: true },
    { key: 'mail.smtp_password', type: 'secret', source: 'unset', configured: false, mask: null, value: null, required: true },
  ],
}

const AI: PlatformService = {
  service: 'ai', state: 'missing', status: 'CLOSED', missing: ['ai.enabled'],
  usage: { calls: 12, workspaces: 3, input_tokens: 100, output_tokens: 40 },
  keys: [
    { key: 'ai.anthropic_key', type: 'secret', source: 'console', configured: true, mask: null, value: null, required: true },
    { key: 'ai.enabled', type: 'bool', source: 'unset', configured: false, mask: null, value: null, required: true },
    { key: 'ai.plan_quotas', type: 'text', source: 'unset', configured: false, mask: null, value: null, required: false },
  ],
}

describe('the provider app screens', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('ar')
  })
  beforeEach(() => vi.restoreAllMocks())

  it('shows the checklist with a verify chip, the addresses, the masked id, and the workspaces in trouble', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META, X], services: [MAIL] })
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-tile-meta'))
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
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META], services: [MAIL] })
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ result: { code: 'accepted' }, providers: [{ ...META, last_check: { code: 'accepted', at: '2026-12-20T10:01:00Z' } }], services: [MAIL] })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-tile-meta'))
    fireEvent.click(await screen.findByTestId('app-test'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/super-admin/oauth-apps/meta/test'))
    expect(await screen.findByText('قبلتها المنصة', { selector: '[data-testid="app-last-check"]' })).toBeInTheDocument()

    // An unsaved draft would be testing keys the server does not have yet.
    fireEvent.change(screen.getByTestId('setting-input-meta_verify_token'), { target: { value: 'a-new-token' } })
    expect(screen.getByTestId('app-test')).toBeDisabled()
    fireEvent.click(screen.getByTestId('settings-save'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'meta.verify_token': 'a-new-token' } }))
  })

  it('shows X as an app of the platform like the others: its consumer keys are entered here, write-only', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META, X], services: [MAIL] })
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-tile-x'))
    expect(await screen.findByTestId('app-screen-x')).toBeInTheDocument()
    expect(screen.getByTestId('app-keys-state')).toHaveTextContent('المفاتيح ناقصة')
    expect(screen.getByTestId('setting-input-x_consumer_secret')).toHaveAttribute('type', 'password')
    expect(screen.getByTestId('setting-input-x_consumer_secret')).toHaveValue('')
    expect(screen.getByTestId('line-x_devaccount')).toBeInTheDocument()
  })

  it('says where each app stands in one word, with the last error, the rotation record and the review the owner sets', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META, X], services: [MAIL] })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-tile-meta'))
    expect(await screen.findByTestId('app-keys-state')).toHaveTextContent('ينتظر مراجعة المزوّد')
    expect(screen.getByTestId('app-last-error')).toHaveTextContent('Alpha Realty')
    expect(screen.getByTestId('app-rotation')).toHaveTextContent('Owner')

    // The review is a choice among chips, saved with the other settings; nothing else is sent.
    fireEvent.click(screen.getByTestId('app-review-chips-approved'))
    fireEvent.click(screen.getByTestId('settings-save'))
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'meta.review_status': 'approved' } }))
  })

  it('draws the system mail as a service of its own with a write-only password', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META], services: [MAIL] })
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-tile-mail'))
    expect(await screen.findByTestId('app-screen-mail')).toHaveTextContent('المفاتيح ناقصة')
    expect(screen.getByTestId('setting-input-mail_smtp_password')).toHaveValue('')
    expect(screen.getByTestId('setting-input-mail_smtp_password')).toHaveAttribute('type', 'password')
  })

  it('draws the AI service closed by default, with counts only and the key write-only', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ providers: [META], services: [MAIL, AI] })
    renderWithProviders(<PlatformApps />)

    fireEvent.click(await screen.findByTestId('app-tile-ai'))
    expect(await screen.findByTestId('app-screen-ai')).toHaveTextContent('مغلق')
    expect(screen.getByTestId('ai-usage')).toHaveTextContent('12')
    expect(screen.getByTestId('setting-input-ai_anthropic_key')).toHaveValue('')
    expect(screen.getByTestId('setting-input-ai_enabled')).toBeInTheDocument()
  })
})
