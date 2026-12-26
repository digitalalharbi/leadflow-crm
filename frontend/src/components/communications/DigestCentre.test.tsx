import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { DigestCentre } from './DigestCentre'

const { calls, state } = vi.hoisted(() => ({ calls: { patch: [] as unknown[], post: [] as string[] }, state: { fail: false } }))

const data = {
  centre: { kinds: { daily_sales: true, weekly_marketing: true, weekly_executive: true, monthly_executive: true }, send_hour: 8, timezone: null, roles: [], detail: 'full' },
  effective_timezone: 'Asia/Riyadh',
  options: { kinds: ['daily_sales', 'weekly_marketing', 'weekly_executive', 'monthly_executive'], roles: ['admin', 'manager', 'sales'], detail: ['brief', 'full'] },
  counts: { logged: 3, failed: 1 },
  log: [
    { id: 'u1', kind: 'daily_sales', to: 'a@example.test', status: 'logged', attempts: 1, error: null, created_at: '2026-11-04T05:00:00Z', sent_at: null },
    { id: 'u2', kind: 'weekly_executive', to: 'b@example.test', status: 'failed', attempts: 3, error: 'smtp refused', created_at: '2026-11-04T05:00:00Z', sent_at: null },
  ],
}

vi.mock('@/lib/api', () => ({
  ApiError: class extends Error {},
  apiGet: vi.fn(() => (state.fail ? Promise.reject(new Error('x')) : Promise.resolve(data))),
  apiPatch: vi.fn((_url: string, body: unknown) => { calls.patch.push(body); return Promise.resolve(data) }),
  apiPost: vi.fn((url: string) => { calls.post.push(url); return Promise.resolve({ delivery: {} }) }),
}))

const wrap = () => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter><DigestCentre /></MemoryRouter></QueryClientProvider>)

describe('digest centre', () => {
  it('saves a choice on the press, shows what was sent and what failed, and retries a failed one', async () => {
    state.fail = false
    wrap()
    expect(await screen.findByTestId('digest-centre')).toBeTruthy()
    expect(screen.getByTestId('digest-failed')).toHaveTextContent('1')

    await userEvent.click(screen.getByTestId('digest-kind-weekly_marketing'))
    await waitFor(() => expect(calls.patch).toContainEqual({ kinds: { weekly_marketing: false } }))
    await userEvent.click(screen.getByTestId('digest-detail-brief'))
    await waitFor(() => expect(calls.patch).toContainEqual({ detail: 'brief' }))
    await userEvent.click(screen.getByTestId('digest-role-manager'))
    await waitFor(() => expect(calls.patch).toContainEqual({ roles: ['manager'] }))

    expect(screen.getByTestId('digest-row-u2')).toHaveTextContent('smtp refused')
    expect(screen.queryByTestId('digest-retry-u1')).toBeNull()
    await userEvent.click(screen.getByTestId('digest-retry-u2'))
    await waitFor(() => expect(calls.post).toContain('/email-deliveries/u2/retry'))
  })

  it('shows one retry row when it cannot be read', async () => {
    state.fail = true
    wrap()
    expect(await screen.findByRole('button')).toBeTruthy()
    expect(screen.queryByTestId('digest-centre')).toBeNull()
  })
})
