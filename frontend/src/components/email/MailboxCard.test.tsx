import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { MailboxCard } from './MailboxCard'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'
import type { MailboxState } from '@/features/mailbox'

const row = { status: 'not_connected', needs_reconnect: false, last_error: null, last_synced_at: null, replies: 0, sends: 0 }

const STATE: MailboxState = {
  active: 'gmail',
  providers: [
    { ...row, key: 'gmail', platform_configured: true, connected: true, address: 'sales@example.test', status: 'connected', replies: 3, sends: 7 },
    { ...row, key: 'outlook', platform_configured: false, connected: false, address: null },
  ],
}

describe('the mailbox card', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => vi.restoreAllMocks())

  it('shows the connected address and what came through it, and a tile the platform has not enabled is disabled', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(STATE)
    renderWithProviders(<MailboxCard />)

    expect(await screen.findByText('sales@example.test')).toBeInTheDocument()
    expect(screen.getByTestId('mailbox-state-gmail')).toHaveTextContent('مربوط')
    expect(screen.getByTestId('mailbox-test-gmail')).toBeInTheDocument()
    expect(screen.getByTestId('mailbox-connect-outlook')).toBeDisabled()
    // No token or secret is ever a field here.
    expect(screen.queryByRole('textbox')).toBeNull()
  })

  it('a mailbox that must be authorised again offers reconnecting, not a test', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      active: null,
      providers: [{ ...row, key: 'gmail', platform_configured: true, connected: false, address: 'sales@example.test', status: 'error', needs_reconnect: true, last_error: 'reauth_required' }, STATE.providers[1]],
    })
    renderWithProviders(<MailboxCard />)

    expect(await screen.findByTestId('mailbox-state-gmail')).toHaveTextContent('أعد الربط')
    expect(screen.queryByTestId('mailbox-test-gmail')).toBeNull()
    expect(screen.getByTestId('mailbox-connect-gmail')).toBeEnabled()
  })

  it('connect asks the server for the provider address and sends the browser there', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ active: null, providers: [{ ...row, key: 'gmail', platform_configured: true, connected: false, address: null }, STATE.providers[1]] })
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ url: 'https://accounts.example.test/consent' })
    const assign = vi.fn()
    Object.defineProperty(window, 'location', { value: { ...window.location, assign }, writable: true })
    renderWithProviders(<MailboxCard />)

    fireEvent.click(await screen.findByTestId('mailbox-connect-gmail'))

    await waitFor(() => expect(assign).toHaveBeenCalledWith('https://accounts.example.test/consent'))
    expect(post).toHaveBeenCalledWith('/integrations/mailbox/gmail/authorize')
  })

  it('shows the mailboxes people connected for themselves, whose they are, and how healthy', async () => {
    const health = { token_expires_at: null, renewable: true, last_synced_at: null, next_attempt_at: null, failures: 0, replies_today: 4, bounces_today: 1, sends_today: 2 }
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      ...STATE,
      mailboxes: [
        { id: 'w1', provider: 'gmail', address: 'sales@example.test', kind: 'workspace', owner: null, connected: true, status: 'connected', needs_reconnect: false, last_error: null, replies: 3, sends: 7, health },
        { id: 'p1', provider: 'outlook', address: 'rep@example.test', kind: 'personal', owner: { id: 'u1', name: 'مندوب' }, connected: true, status: 'connected', needs_reconnect: false, last_error: null, replies: 0, sends: 0, health },
      ],
    })
    renderWithProviders(<MailboxCard />)

    const personal = await screen.findByTestId('mailbox-personal-p1')
    expect(personal).toHaveTextContent('rep@example.test')
    expect(personal).toHaveTextContent('مندوب')
    // The shared mailbox tile carries its own health strip too.
    expect(screen.getAllByTestId('mailbox-health')).toHaveLength(2)
    expect(screen.getAllByTestId('mailbox-health-bounces')).toHaveLength(2)
  })
})
