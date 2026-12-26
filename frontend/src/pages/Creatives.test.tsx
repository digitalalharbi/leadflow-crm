import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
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

describe('Creatives compact cards', () => {
  it('draws one small card per creative and one verdict strip for the whole list', () => {
    mount()
    expect(within(screen.getByTestId('creative-grid')).getAllByTestId('creative-card')).toHaveLength(3)
    expect(screen.getAllByTestId('creatives-verdict-strip')).toHaveLength(1)
    expect(screen.queryByTestId('creative-verdict')).toBeNull()
  })

  it('marks a tired creative and a fresh one on the card, and counts them once in the strip', () => {
    mount()
    const cards = screen.getAllByTestId('creative-card')
    expect(cards[0].getAttribute('data-tone')).toBe('warn')
    expect(cards[1].getAttribute('data-tone')).toBe('good')
    expect(screen.getByTestId('verdict-replace').textContent).toMatch(/1/)
  })

  it('has no verdict for a creative with no fatigue signal, and keeps the full name on hover', () => {
    mount()
    expect(screen.getAllByTestId('creative-card')[2].getAttribute('data-tone')).toBe('none')
    expect(screen.getByTestId('verdict-none').textContent).toMatch(/1/)
    expect(screen.getAllByTitle(longName).length).toBeGreaterThan(0)
  })

  it('shows one action, and the rest after the more button is pressed', () => {
    mount()
    const card = screen.getAllByTestId('creative-card')[0]
    expect(within(card).getByTestId('act-copy')).toBeTruthy()
    expect(within(card).queryByTestId('act-pause')).toBeNull()
    fireEvent.click(within(card).getByTestId('creative-more'))
    for (const id of ['act-hook', 'act-variation', 'act-duplicate', 'act-pause', 'act-replace']) expect(within(card).getByTestId(id)).toBeTruthy()
  })
})
