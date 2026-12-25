import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { NotificationChannels } from './NotificationChannels'

const { state } = vi.hoisted(() => ({ state: { mail: 'awaiting_credentials', wa: 'not_connected' } }))
vi.mock('@/lib/api', () => ({
  apiGet: vi.fn(() => Promise.resolve({ whatsapp: { state: state.wa }, email: { state: state.mail }, rules: {}, approvals: { waiting: 0 } })),
}))

const wrap = () => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter><NotificationChannels /></MemoryRouter></QueryClientProvider>)

describe('notification channels', () => {
  it('always has the in-product channel, and calls email and WhatsApp optional when they are not set up', async () => {
    wrap()
    expect(screen.getByTestId('metric-nc-app')).toHaveAttribute('data-tone', 'good')
    const email = await screen.findByTestId('metric-nc-email')
    // Not set up is neutral, never a failure colour: the alerts still arrive inside the product.
    await vi.waitFor(() => expect(email).toHaveAttribute('data-tone', 'neutral'))
    expect(screen.getByTestId('metric-nc-whatsapp')).toHaveAttribute('data-tone', 'neutral')
  })

  it('turns an extra channel good once the workspace has it configured', async () => {
    state.mail = 'configured'
    wrap()
    await vi.waitFor(() => expect(screen.getAllByTestId('metric-nc-email').at(-1)).toHaveAttribute('data-tone', 'good'))
  })
})
