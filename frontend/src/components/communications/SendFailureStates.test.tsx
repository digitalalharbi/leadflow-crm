import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { WhatsappCentre } from './WhatsappCentre'
import { SendRules } from './SendRules'
import { ChannelFunnelBoard } from './ChannelFunnelBoard'

vi.mock('@/lib/api', () => {
  class ApiError extends Error {
    status: number
    constructor(status: number) { super('x'); this.status = status }
  }
  return {
    ApiError,
    apiGet: vi.fn(() => Promise.reject(new ApiError(500))),
    apiPost: vi.fn(),
    apiPatch: vi.fn(),
    apiGetPaginated: vi.fn().mockResolvedValue({ data: [], meta: undefined }),
  }
})

const wrap = (ui: React.ReactElement) => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>)

describe('a failed read is never a blank or a wrong claim', () => {
  it('shows a retry, not "not connected", when the channels cannot be read', async () => {
    wrap(<WhatsappCentre />)
    expect(await screen.findByTestId('wa-failed')).toBeTruthy()
    expect(screen.getByTestId('wa-failed-retry')).toBeTruthy()
    expect(screen.queryByTestId('wa-connect')).toBeNull()
  })

  it('shows a retry in place of the send rules', async () => {
    wrap(<SendRules />)
    expect(await screen.findByTestId('rules-failed')).toBeTruthy()
    expect(screen.queryByTestId('send-rules')).toBeNull()
  })

  it('shows a retry in place of the channel funnel', async () => {
    wrap(<ChannelFunnelBoard channel="whatsapp" />)
    expect(await screen.findByTestId('funnel-failed')).toBeTruthy()
  })
})
