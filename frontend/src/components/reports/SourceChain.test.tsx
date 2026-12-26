import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { attributionQuery } from '@/features/integrationCommand'
import { SourceQualityList } from './ChainSections'
import { chainLeadsHref, sourceLeadsHref } from './SourceChain'

const { campaigns, ads } = vi.hoisted(() => ({
  campaigns: { data: { campaigns: [
    { id: 'c1', name: 'حملة أ', platform: 'snapchat', leads: 12, qualified: 2, won: 0 },
    { id: 'c2', name: 'حملة صامتة', platform: 'snapchat', leads: 0, qualified: 0, won: 0 },
  ] }, isLoading: false },
  ads: { data: { creatives: [
    { id: 'a1', name: 'إعلان 1', campaign: { id: 'c1', name: 'حملة أ' }, leads: 9, qualified: 1, won: 0 },
    { id: 'a2', name: 'إعلان آخر', campaign: { id: 'zz', name: 'غيرها' }, leads: 3, qualified: 1, won: 0 },
  ] }, isLoading: false },
}))

vi.mock('@/features/campaigns', async (orig) => ({ ...(await orig<typeof import('@/features/campaigns')>()), useCampaigns: () => campaigns }))
vi.mock('@/features/creatives', async (orig) => ({ ...(await orig<typeof import('@/features/creatives')>()), useCreatives: () => ads }))

function app(node: React.ReactNode, channels: unknown[] = []) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  client.setQueryData(attributionQuery(30, null).queryKey, { days: 30, window_days: 7, total: {}, channels, campaigns: [], reasons: [], not_evaluated: 0 })

  return render(<QueryClientProvider client={client}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)
}

const rows = [{ source: 'snap', family: 'snapchat', values: ['snap', 'snapchat'], leads: 12, qualified: 2, interested: 0, visit: 0, reservation: 0, won: 0 }]

describe('source to campaign to ad chain', () => {
  it('opens exactly the leads the source counted, with every stored spelling', () => {
    expect(sourceLeadsHref(['snap', 'snapchat'], 'snap')).toBe('/leads?platform=snap&platform=snapchat')
    expect(sourceLeadsHref(undefined, 'unknown')).toBeNull()
  })

  it('goes down from a source to its campaigns with leads and to each campaign\'s own ads only', () => {
    app(<SourceQualityList rows={rows} drill={{ days: 30 }} />, [{ channel: 'snapchat', eligible: 12, verified: 7, inferred: 3, unattributed: 2, percent: 83 }])
    expect(screen.queryByTestId('source-chain')).toBeNull()
    // The source row opens the same window its number was counted over, with every stored spelling.
    expect(screen.getByTestId('source-open-leads').getAttribute('href')).toBe(sourceLeadsHref(['snap', 'snapchat'], 'snap', 30))
    expect(screen.getByTestId('source-open-leads').getAttribute('href')).toMatch(/^\/leads\?platform=snap&platform=snapchat&date_from=\d{4}-\d{2}-\d{2}&date_to=\d{4}-\d{2}-\d{2}$/)

    fireEvent.click(within(screen.getByTestId('source-quality-row')).getAllByRole('button')[0])

    const evidence = screen.getByTestId('source-evidence')
    expect(evidence.textContent).toContain('7')
    expect(evidence.textContent).toContain('/ 12')
    const chain = screen.getByTestId('source-chain')
    expect(within(chain).getAllByTestId('chain-campaign')).toHaveLength(1)
    expect(within(chain).getAllByTestId('chain-ad').map((x) => x.textContent)).toHaveLength(1)
    // Each campaign and ad opens the leads linked to it (the column its number is counted from), over the same window.
    const links = within(chain).getAllByTestId('source-open-leads').map((a) => a.getAttribute('href'))
    expect(links[0]).toBe(chainLeadsHref('campaign', 'c1', 30))
    expect(links[1]).toBe(chainLeadsHref('ad', 'a1', 30))
    expect(links[0]).toMatch(/^\/leads\?campaign_ref=c1&date_from=\d{4}-\d{2}-\d{2}&date_to=\d{4}-\d{2}-\d{2}$/)
    expect(chain.textContent).not.toContain('غيرها')
    expect(chain.textContent).not.toContain('حملة صامتة')
  })

  it('counts the window as N calendar days including today', () => {
    const [, from, to] = /date_from=([\d-]+)&date_to=([\d-]+)/.exec(chainLeadsHref('ad', 'x', 7)) as unknown as [string, string, string]
    expect(Math.round((Date.parse(to) - Date.parse(from)) / 86400000)).toBe(6)
  })

  it('shows no evidence line when the ledger has nothing for the source', () => {
    app(<SourceQualityList rows={rows} drill={{ days: 30 }} />, [{ channel: 'tiktok', eligible: 5, verified: 5, inferred: 0, unattributed: 0, percent: 100 }])
    fireEvent.click(within(screen.getByTestId('source-quality-row')).getAllByRole('button')[0])
    expect(screen.queryByTestId('source-evidence')).toBeNull()
  })

  it('carries the project the board was cut to, in the link and in the evidence it reads', () => {
    expect(sourceLeadsHref(['snap'], 'snap', 30, 'p-1')).toMatch(/&project_id=p-1$/)
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    client.setQueryData(attributionQuery(30, 'p-1').queryKey, { days: 30, window_days: 7, total: {}, channels: [{ channel: 'snapchat', eligible: 4, verified: 1, inferred: 1, unattributed: 2, percent: 50 }], campaigns: [], reasons: [], not_evaluated: 0 })
    render(<QueryClientProvider client={client}><MemoryRouter><SourceQualityList rows={rows} drill={{ days: 30, projectId: 'p-1' }} /></MemoryRouter></QueryClientProvider>)
    expect(screen.getByTestId('source-open-leads').getAttribute('href')).toContain('project_id=p-1')
    fireEvent.click(within(screen.getByTestId('source-quality-row')).getAllByRole('button')[0])
    expect(screen.getByTestId('source-evidence').textContent).toContain('/ 4')
  })

  it('is plain without drill: no open target and no chain', () => {
    app(<SourceQualityList rows={rows} />)
    expect(screen.queryByTestId('source-open-leads')).toBeNull()
    expect(within(screen.getByTestId('source-quality-row')).queryAllByRole('button')).toHaveLength(0)
  })
})
