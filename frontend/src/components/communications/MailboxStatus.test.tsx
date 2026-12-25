import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MailboxStatus } from './MailboxStatus'

const { state } = vi.hoisted(() => ({ state: { mailboxes: [] as unknown[], forbidden: false } }))

vi.mock('@/lib/api', () => {
  class ApiError extends Error {
    status: number
    constructor(status: number) { super('x'); this.status = status }
  }
  return {
    ApiError,
    apiGet: vi.fn(() => (state.forbidden ? Promise.reject(new ApiError(403)) : Promise.resolve({ providers: [], active: null, mailboxes: state.mailboxes }))),
  }
})

const health = (over: Record<string, unknown> = {}) => ({ token_expires_at: null, renewable: true, last_synced_at: new Date().toISOString(), next_attempt_at: null, failures: 0, replies_today: 1, bounces_today: 0, sends_today: 2, ...over })
const box = (id: string, over: Record<string, unknown> = {}) => ({ id, provider: 'gmail', address: `${id}@example.test`, kind: 'workspace', owner: null, connected: true, status: 'connected', needs_reconnect: false, last_error: null, replies: 0, sends: 0, health: health(), ...over })

const wrap = () => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter><MailboxStatus /></MemoryRouter></QueryClientProvider>)

describe('mailbox status', () => {
  it('shows a healthy mailbox as good and a dead one as bad with a way to fix it', async () => {
    state.forbidden = false
    state.mailboxes = [box('ok'), box('dead', { needs_reconnect: true })]
    wrap()
    expect(await screen.findByTestId('mailbox-card-ok')).toHaveAttribute('data-tone', 'good')
    expect(screen.getByTestId('mailbox-card-dead')).toHaveAttribute('data-tone', 'bad')
  })

  it('says where mail leaves from when no mailbox is connected, with a way to connect one', async () => {
    state.forbidden = false
    state.mailboxes = []
    wrap()
    expect(await screen.findByTestId('mailbox-none')).toBeTruthy()
    expect(screen.getByTestId('mailbox-connect')).toHaveAttribute('href', '/integrations')
  })

  it('draws nothing for a person who may not see the workspace mailboxes', async () => {
    state.forbidden = true
    const { container } = wrap()
    await new Promise((r) => setTimeout(r, 50))
    expect(container.querySelector('[data-testid^="mailbox"]')).toBeNull()
  })
})
