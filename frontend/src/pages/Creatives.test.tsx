import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { CreativesPage } from './Creatives'
import { useAuth } from '@/stores/auth'

const { longName, row } = vi.hoisted(() => ({
  longName: 'إعلان فيديو طويل الاسم جدًا يتجاوز عرض البطاقة بكثير ولا ينتهي أبدًا هنا',
  row: (id: string, name: string, fatigue: number | null) => ({
    id, name, status: 'active', platform: 'meta', campaign: { id: 'c', name: 'حملة' }, ad_set: null, on_platform: true,
    creative: { external_id: null, format: 'video', headline: null, body: null, thumbnail_url: null },
    spend: 100, impressions: 1000, clicks: 20, ctr: null, leads: 3, qualified: 1, won: 0, revenue: 0, cpql: null, fatigue, drafts: 0,
  }),
}))

vi.mock('@/features/creatives', async (orig) => ({
  ...(await orig<typeof import('@/features/creatives')>()),
  useCreatives: () => ({
    isLoading: false,
    data: { currency: 'SAR', creatives: [row('a', longName, 60), row('b', 'إعلان ثاني', 10), row('c', 'إعلان بلا إشارة', null)] },
  }),
  useDrafts: () => ({ data: { drafts: [] }, isLoading: false }),
}))

function mount() {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['campaigns.view'] } as never })
  return render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><CreativesPage /></MemoryRouter></QueryClientProvider>)
}

describe('Creatives verdict cards', () => {
  it('draws one card and one verdict per creative', () => {
    mount()
    expect(within(screen.getByTestId('creative-grid')).getAllByTestId('creative-card')).toHaveLength(3)
    expect(screen.getAllByTestId('creative-verdict')).toHaveLength(3)
  })

  it('says replace for a tired creative and keep for a fresh one', () => {
    mount()
    const verdicts = screen.getAllByTestId('creative-verdict')
    expect(verdicts[0].getAttribute('data-tone')).toBe('warn')
    expect(verdicts[1].getAttribute('data-tone')).toBe('good')
  })

  it('shows a dash, not a verdict, when there is no fatigue signal, and the full name on hover', () => {
    mount()
    expect(screen.getAllByTestId('creative-verdict')[2].textContent).toContain('—')
    expect(screen.getAllByTitle(longName).length).toBeGreaterThan(0)
  })
})
