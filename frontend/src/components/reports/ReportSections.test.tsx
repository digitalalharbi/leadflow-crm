import { beforeEach, describe, expect, it } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ComparisonSection, FunnelSection, PlatformsSection, TeamSection, useReportCtx } from './ReportSections'
import type { SharedReportData } from '@/features/reportShares'

const base: SharedReportData = {
  report: { name: 'r', template: 'executive', days: 30, from: '2026-11-20', to: '2026-12-19', generated_at: '2026-12-19T10:00:00Z', currency: 'SAR', compare: false, refresh_seconds: 60, previous: { from: '2026-10-21', to: '2026-11-19' } },
  sections: [],
  workspace: { name: null, color: null, logo_url: null },
}

function Probe({ data, children }: { data: SharedReportData; children: (ctx: ReturnType<typeof useReportCtx>) => React.ReactNode }) {
  return <>{children(useReportCtx(data))}</>
}

describe('report sections render through the shared boards', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('the comparison board shows a dash for a figure with no earlier value and never a fall', () => {
    const data = { ...base, comparison: [{ key: 'leads' as const, current: 120, previous: 100 }, { key: 'won' as const, current: 5, previous: null }] }
    renderWithProviders(<Probe data={data}>{(ctx) => <ComparisonSection ctx={ctx} />}</Probe>)
    expect(within(screen.getByTestId('trend-leads')).getByTestId('change-pill')).toHaveTextContent('+20%')
    expect(within(screen.getByTestId('trend-won')).getByTestId('change-pill')).toHaveTextContent('—')
    expect(within(screen.getByTestId('trend-won')).getByTestId('change-pill').getAttribute('data-kind')).toBe('none')
  })

  it('renders nothing for a section the server left out', () => {
    const { container } = renderWithProviders(<Probe data={base}>{(ctx) => <ComparisonSection ctx={ctx} />}</Probe>)
    expect(container.querySelector('[data-testid="shared-comparison"]')).toBeNull()
  })

  it('platforms offer only the figures the report carries: no spend metric when spend was withheld', () => {
    const data = { ...base, platforms: [{ key: 'meta', leads: 10 }, { key: 'snapchat', leads: 5 }] }
    renderWithProviders(<Probe data={data}>{(ctx) => <PlatformsSection ctx={ctx} />}</Probe>)
    expect(screen.getByTestId('ranked-metric-leads')).toBeInTheDocument()
    expect(screen.queryByTestId('ranked-metric-spend')).toBeNull()
    expect(screen.queryByTestId('ranked-metric-revenue')).toBeNull()
  })

  it('the funnel hides cost when the server sent none', () => {
    const data = { ...base, funnel: [{ key: 'leads' as const, count: 10, rate: 100, lost: null }, { key: 'won' as const, count: 1, rate: 10, lost: 90 }] }
    renderWithProviders(<Probe data={data}>{(ctx) => <FunnelSection ctx={ctx} />}</Probe>)
    expect(within(screen.getByTestId('funnel-leak')).getByText('90%')).toBeInTheDocument()
  })

  it('the team is one ring and ranked board; a figure the owner left out is not offered and a missing response time is a dash', () => {
    const data = { ...base, team: [{ name: 'أ', leads: 10, won: 2, response_minutes: null }, { name: 'ب', leads: 6, won: 1, response_minutes: 12 }] } as unknown as SharedReportData
    renderWithProviders(<Probe data={data}>{(ctx) => <TeamSection ctx={ctx} />}</Probe>)
    expect(screen.getByTestId('team-board')).toBeInTheDocument()
    expect(screen.getByTestId('ranked-metric-won')).toBeInTheDocument()
    expect(screen.queryByTestId('ranked-metric-score')).toBeNull()
    expect(screen.queryByTestId('ranked-metric-qualified')).toBeNull()
    fireEvent.click(screen.getByTestId('ranked-metric-response_minutes'))
    expect(within(screen.getByTestId('ranked-row-أ-0')).getByText('—')).toBeInTheDocument()
    expect(screen.getByTestId('ranked-total').textContent).toBe('—')
  })
})

describe('the funnel in a report carries the period before only when the data does', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  const funnel = (extra: object) => [
    { key: 'leads' as const, count: 10, rate: 100, lost: null, ...extra },
    { key: 'qualified' as const, count: 5, rate: 50, lost: 50, ...extra },
  ]

  it('draws a change pill per step for a comparing report and none without the earlier figures', () => {
    const { unmount } = renderWithProviders(<Probe data={{ ...base, funnel: funnel({ previous: 8 }) }}>{(ctx) => <FunnelSection ctx={ctx} />}</Probe>)
    expect(screen.getAllByTestId('change-pill')).toHaveLength(2)
    unmount()
    renderWithProviders(<Probe data={{ ...base, funnel: funnel({}) }}>{(ctx) => <FunnelSection ctx={ctx} />}</Probe>)
    expect(screen.queryAllByTestId('change-pill')).toHaveLength(0)
  })

  it('a null earlier figure is a dash, never a fall', () => {
    renderWithProviders(<Probe data={{ ...base, funnel: funnel({ previous: null }) }}>{(ctx) => <FunnelSection ctx={ctx} />}</Probe>)
    for (const pill of screen.getAllByTestId('change-pill')) expect(pill.getAttribute('data-kind')).toBe('none')
  })
})

describe('the ranked boards carry the period before only when the data does', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('a platform row shows its change, a dash when it was absent before, and nothing without the earlier figures', () => {
    const rows = [{ key: 'meta', leads: 10, previous: { leads: 5 } }, { key: 'snapchat', leads: 4, previous: { leads: null } }]
    const { unmount } = renderWithProviders(<Probe data={{ ...base, platforms: rows }}>{(ctx) => <PlatformsSection ctx={ctx} />}</Probe>)
    const pills = screen.getAllByTestId('change-pill')
    expect(pills).toHaveLength(2)
    expect(pills[0]).toHaveTextContent('+100%')
    expect(pills[1].getAttribute('data-kind')).toBe('none')
    unmount()
    renderWithProviders(<Probe data={{ ...base, platforms: [{ key: 'meta', leads: 10 }, { key: 'snapchat', leads: 4 }] }}>{(ctx) => <PlatformsSection ctx={ctx} />}</Probe>)
    expect(screen.queryAllByTestId('change-pill')).toHaveLength(0)
  })
})
