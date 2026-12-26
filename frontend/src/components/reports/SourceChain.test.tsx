import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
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

const rows = [{ source: 'snap', family: 'snapchat', values: ['snap', 'snapchat'], leads: 12, qualified: 2, interested: 0, visit: 0, reservation: 0, won: 0 }]

describe('source to campaign to ad chain', () => {
  it('opens exactly the leads the source counted, with every stored spelling', () => {
    expect(sourceLeadsHref(['snap', 'snapchat'], 'snap')).toBe('/leads?platform=snap&platform=snapchat')
    expect(sourceLeadsHref(undefined, 'unknown')).toBeNull()
  })

  it('goes down from a source to its campaigns with leads and to each campaign\'s own ads only', () => {
    render(<MemoryRouter><SourceQualityList rows={rows} drill={{ days: 30 }} /></MemoryRouter>)
    expect(screen.queryByTestId('source-chain')).toBeNull()
    expect(screen.getByTestId('source-open-leads').getAttribute('href')).toBe('/leads?platform=snap&platform=snapchat')

    fireEvent.click(within(screen.getByTestId('source-quality-row')).getAllByRole('button')[0])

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

  it('is plain without drill: no open target and no chain', () => {
    render(<MemoryRouter><SourceQualityList rows={rows} /></MemoryRouter>)
    expect(screen.queryByTestId('source-open-leads')).toBeNull()
    expect(within(screen.getByTestId('source-quality-row')).queryAllByRole('button')).toHaveLength(0)
  })
})
