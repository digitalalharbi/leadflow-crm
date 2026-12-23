import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { apiGet } from '@/lib/api'

vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), apiGet: vi.fn() }))

import { ReportBoards } from './ReportBoards'
import { CampaignsSection, PlatformsSection, SourcesSection } from './ReportSections'
import { LossReasonsSection } from './SalesIntelSections'

const base = { report: { name: '', template: 'management', days: 30, from: '2026-12-01', to: '2026-12-10', generated_at: '', currency: 'SAR', compare: false, refresh_seconds: 60 }, sections: [], workspace: { name: null, color: null, logo_url: null } }

describe('ReportBoards', () => {
  beforeEach(async () => { HTMLElement.prototype.scrollTo = vi.fn(); await i18n.changeLanguage('ar') })

  it('draws the platform and source boards from the one report payload, each step a chip of the same board', async () => {
    vi.mocked(apiGet).mockResolvedValue({
      ...base,
      platforms: [{ key: 'meta', leads: 10, qualified: 6, won: 2 }, { key: 'tiktok', leads: 4, qualified: 1, won: 0 }],
      sources: [{ platform: 'meta', leads: 10, contacted: 8, qualified: 6, won: 2, score: null, response_minutes: null }],
    })
    renderWithProviders(
      <ReportBoards sections={['platforms', 'sources']} filters={{ date_from: '2026-12-01', date_to: '2026-12-10' }} hasData={(d) => (d.platforms?.length ?? 0) > 0} testId="x">
        {(ctx) => <><PlatformsSection ctx={ctx} /><SourcesSection ctx={ctx} /></>}
      </ReportBoards>,
    )
    await waitFor(() => expect(screen.getByTestId('platforms-board')).toBeInTheDocument())
    expect(screen.getAllByTestId('ranked-metric-qualified').length).toBeGreaterThan(0)
    expect(screen.getByTestId('sources-board')).toBeInTheDocument()
    // The screen's filters go to the server; nothing is hidden by the page.
    const params = vi.mocked(apiGet).mock.calls[0][1] as Record<string, unknown>
    expect(params.sections).toEqual(['platforms', 'sources'])
    expect(params.date_from).toBe('2026-12-01')
  })

  it('offers no cost chip for campaigns nobody has costed, and says nothing when there is nothing', async () => {
    vi.mocked(apiGet).mockResolvedValueOnce({ ...base, campaigns: [{ name: 'حملة أ', platform: 'meta', leads: 3, qualified: 1, interested: 1, visits: 0, reservations: 0, won: 0 }] })
    const { unmount } = renderWithProviders(
      <ReportBoards sections={['campaigns']} filters={{}} hasData={(d) => (d.campaigns?.length ?? 0) > 0} testId="c">{(ctx) => <CampaignsSection ctx={ctx} />}</ReportBoards>,
    )
    await waitFor(() => expect(screen.getByTestId('campaigns-board')).toBeInTheDocument())
    expect(screen.queryByTestId('ranked-metric-spend')).toBeNull()
    expect(vi.mocked(apiGet).mock.calls.at(-1)?.[1]).toMatchObject({ days: 30 })
    unmount()

    vi.mocked(apiGet).mockResolvedValueOnce({ ...base, loss_reasons: { total: 0, rows: [] } })
    renderWithProviders(
      <ReportBoards sections={['loss_reasons']} filters={{}} hasData={(d) => (d.loss_reasons?.rows.length ?? 0) > 0} testId="l">{(ctx) => <LossReasonsSection ctx={ctx} />}</ReportBoards>,
    )
    await waitFor(() => expect(screen.queryByTestId('l')).toBeNull())
    expect(screen.queryByTestId('loss-reasons-board')).toBeNull()
  })
})
