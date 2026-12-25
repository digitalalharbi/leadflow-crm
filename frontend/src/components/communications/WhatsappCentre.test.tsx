import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { WhatsappCentre } from './WhatsappCentre'

const { state } = vi.hoisted(() => ({
  state: {
    wa: 'sandbox' as string,
    funnel: { channel: 'whatsapp', days: 30, total: 5, stages: { accepted: 5, delivered: null, read: null, answered: 2 }, people: { reached: 5, answered: 2 }, failed: 1, pending: 0, unknown: 2 } as Record<string, unknown>,
  },
}))

vi.mock('@/lib/api', () => {
  class ApiError extends Error {
    status: number
    constructor(status: number) { super('x'); this.status = status }
  }
  return {
  ApiError,
  apiGet: vi.fn((path: string) => {
    if (path === '/communications/channels') {
      return Promise.resolve({
        whatsapp: { provider: 'meta', label: 'Meta', official: true, state: state.wa, can_send: true, capabilities: {}, catalogue: [], templates: { active: 1, approved: 1 } },
        email: { provider: 'smtp', state: 'configured', can_send: true, replies_tracked: true },
        rules: { whatsapp_window_hours: 24, template_only_outside_window: true, opt_out_respected: true, per_lead_per_minute: 3, quiet_hours: { enabled: true, start: '22:00', end: '07:00' } },
        approvals: { waiting: 0 },
      })
    }
    if (path.startsWith('/communications/funnel')) return Promise.resolve(state.funnel)
    return Promise.reject(new ApiError(403))
  }),
  apiPost: vi.fn(),
  apiPatch: vi.fn(),
  apiGetPaginated: vi.fn().mockResolvedValue({ data: [], meta: undefined }),
  }
})
vi.mock('@/components/whatsapp/WhatsappTemplatesPanel', () => ({ WhatsappTemplatesPanel: () => <div data-testid="stub-templates" /> }))
vi.mock('@/components/whatsapp/WhatsappReviewQueue', () => ({ WhatsappReviewQueue: () => <div data-testid="stub-reviews" /> }))
vi.mock('@/components/whatsapp/WhatsappTemplateGallery', () => ({ WhatsappTemplateGallery: () => <div data-testid="stub-gallery" /> }))

const wrap = () => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter><WhatsappCentre /></MemoryRouter></QueryClientProvider>)

describe('whatsapp centre', () => {
  it('explains the window, the template rule and quiet hours from the server rules', async () => {
    state.wa = 'configured'
    wrap()
    expect(await screen.findByTestId('wa-rule-window')).toHaveTextContent('24')
    expect(screen.getByTestId('wa-rule-quiet')).toHaveTextContent('22:00')
    expect(screen.getByTestId('wa-rule-optout')).toBeTruthy()
    expect(screen.getByTestId('stub-templates')).toBeTruthy()
    expect(screen.getByTestId('stub-reviews')).toBeTruthy()
  })

  it('leaves delivered and read as a dash when the provider never reported them, and counts unknown apart', async () => {
    state.wa = 'configured'
    wrap()
    const board = await screen.findByTestId('funnel-board-whatsapp')
    expect(board).toBeTruthy()
    expect(screen.getByTestId('funnel-apart-whatsapp')).toHaveTextContent('2')
    expect(board.textContent).toContain('—')
  })

  it('offers to connect when the channel has no credentials, instead of an empty strip', async () => {
    state.wa = 'awaiting_credentials'
    wrap()
    expect(await screen.findByTestId('wa-connect')).toBeTruthy()
    expect(screen.getByTestId('wa-connect-open')).toHaveAttribute('href', '/integrations')
    expect(screen.queryByTestId('wa-state')).toBeNull()
  })

  it('says so when nothing went out, rather than drawing an empty funnel', async () => {
    state.wa = 'configured'
    state.funnel = { ...state.funnel, total: 0 }
    wrap()
    expect(await screen.findByTestId('funnel-empty-whatsapp')).toBeTruthy()
    expect(screen.queryByTestId('funnel-board-whatsapp')).toBeNull()
  })
})
