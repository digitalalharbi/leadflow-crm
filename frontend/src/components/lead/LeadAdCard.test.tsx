import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { useAuth } from '@/stores/auth'
import { LeadAdCard } from './LeadAdCard'

const get = vi.fn()
vi.mock('@/lib/api', () => ({ apiGet: (url: string, params?: unknown) => get(url, params) }))

const chain = { chain: [{ level: 'campaign', id: 'c1', name: 'حملة' }, { level: 'ad_set', id: null, name: null }, { level: 'ad', id: null, name: null }] }
const rows = { rows: [{ external_id: 'c1', name: 'حملة', kpis: { lost: { value: 3 } }, breakdown: { lost_reasons: [{ key: 'price', label: 'السعر', count: 2 }, { key: 'unspecified', label: null, count: 1 }], last_outcomes: [{ outcome: 'no_answer', count: 1 }] } }] }

function mount(permissions: string[]) {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions } as never })
  get.mockImplementation((url: string) => Promise.resolve(url.includes('ad-chain') ? chain : rows))
  render(<QueryClientProvider client={new QueryClient()}><LeadAdCard leadId="l1" createdAt={new Date().toISOString()} /></QueryClientProvider>)
}

describe('lead ad card', () => {
  it('shows lost reasons that add up and the last call outcome for a person who may read campaigns', async () => {
    mount(['leads.view', 'campaigns.view'])
    expect(await screen.findByTestId('lead-ad-lost-price')).toBeTruthy()
    expect(screen.getByTestId('lead-ad-lost-unspecified')).toBeTruthy()
    expect(screen.getByTestId('lead-ad-outcome-no_answer')).toBeTruthy()
  })

  it('never asks for the ad figures without the campaigns permission', async () => {
    mount(['leads.view'])
    await screen.findByTestId('lead-ad-name')
    expect(get.mock.calls.some(([u]) => String(u).includes('ad-kpis'))).toBe(false)
    expect(screen.queryByTestId('lead-ad-breakdown')).toBeNull()
  })
})
