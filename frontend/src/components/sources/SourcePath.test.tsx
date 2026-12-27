import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { describe, expect, it, vi } from 'vitest'
import '@/i18n'
import { ContentAttribution } from './SourcePath'

const apiGet = vi.fn()
vi.mock('@/lib/api', () => ({ apiGet: (...a: unknown[]) => apiGet(...a) }))

const steps = ['leads', 'qualified', 'interested', 'opportunity', 'visit', 'reservation', 'won'].map((key, i) => ({ key, count: 20 - i * 3, href: `/leads?funnel=${key}` }))

function show() {
  render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ContentAttribution contentId="CR1" /></MemoryRouter></QueryClientProvider>)
}

describe('SourcePath', () => {
  it('asks for the branch by its content id and each step links to the list it counts', async () => {
    apiGet.mockResolvedValue({ branch: { content: 'CR1' }, steps, lost: { count: 2, href: '/leads?status%5B%5D=lost' }, revenue: 5000, won_unpriced: 0 })
    show()
    const items = await screen.findAllByTestId('path-step')
    expect(items).toHaveLength(7)
    expect(apiGet).toHaveBeenCalledWith('/ad-hierarchy/path', { hier: { content: 'CR1' } })
    expect(items[3].querySelector('a')).toHaveAttribute('href', '/leads?funnel=opportunity')
    expect(screen.getByTestId('path-lost')).toHaveAttribute('href', '/leads?status%5B%5D=lost')
  })

  it('shows a dash, not zero, when no won lead carries a value, and says how many are unpriced', async () => {
    apiGet.mockResolvedValue({ branch: { content: 'CR1' }, steps, lost: { count: 0, href: '/leads' }, revenue: null, won_unpriced: 2 })
    show()
    expect(await screen.findByTestId('path-revenue')).toHaveTextContent('—')
    expect(screen.getByTestId('path-unpriced')).toBeInTheDocument()
  })
})
