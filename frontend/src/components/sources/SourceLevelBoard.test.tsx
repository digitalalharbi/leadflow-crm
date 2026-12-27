import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { describe, expect, it, vi } from 'vitest'
import '@/i18n'
import { SourceLevelBoard } from './SourceLevelBoard'

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockResolvedValue({
    rows: [
      { level: 'source', id: 'meta', kind: 'ad', leads: 12, registrations: 12, duplicates: 1, levels: { campaign: 'yes', ad_set: 'yes', ad: 'yes', form: 'yes' }, href: '/leads?hier%5Bsource%5D=meta' },
      { level: 'source', id: 'manual', kind: 'manual', leads: 3, registrations: null, duplicates: null, levels: { campaign: null, ad_set: null, ad: null, form: null }, href: '/leads?hier%5Bsource%5D=manual' },
    ],
  }),
}))

describe('SourceLevelBoard', () => {
  it('shows every source with its kind, the lead number opens its list, and no registration reads as a dash not zero', async () => {
    render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><SourceLevelBoard range={{}} /></MemoryRouter></QueryClientProvider>)

    const cards = await screen.findAllByTestId('source-card')
    expect(cards.map((c) => c.getAttribute('data-kind'))).toEqual(['ad', 'manual'])
    expect(screen.getAllByTestId('source-leads')[0]).toHaveAttribute('href', '/leads?hier%5Bsource%5D=meta')
    expect(screen.getAllByTestId('source-registrations')[1]).toHaveTextContent('—')
    expect(screen.getAllByTestId('source-registrations')[0]).not.toHaveTextContent('—')
  })
})
