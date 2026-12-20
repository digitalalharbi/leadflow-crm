import { beforeEach, describe, expect, it } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { useReportCtx } from './ReportSections'
import { AutomationShareSection, LossReasonsSection, SalesBreakdownSection, SalesIntelSection } from './SalesIntelSections'
import type { SharedReportData } from '@/features/reportShares'

const base: SharedReportData = {
  report: { name: 'r', template: 'management', days: 30, from: '2026-11-20', to: '2026-12-19', generated_at: '2026-12-19T10:00:00Z', currency: 'SAR', compare: true, refresh_seconds: 60, previous: { from: '2026-10-21', to: '2026-11-19' } },
  sections: [],
  workspace: { name: null, color: null, logo_url: null },
}

function Probe({ data, children }: { data: SharedReportData; children: (ctx: ReturnType<typeof useReportCtx>) => React.ReactNode }) {
  return <>{children(useReportCtx(data))}</>
}

describe('sales intelligence sections', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows this period against the last, and a dash where a figure is unknown or has no earlier value', () => {
    const data = { ...base, sales_intel: { figures: { conversion_rate: 12, response_minutes: 20, cycle_days: null }, previous: { conversion_rate: 10, response_minutes: 40, cycle_days: 5 } } }
    renderWithProviders(<Probe data={data}>{(ctx) => <SalesIntelSection ctx={ctx} />}</Probe>)

    expect(within(screen.getByTestId('trend-conversion_rate')).getByTestId('change-pill')).toHaveTextContent('+20%')
    // Response time fell from 40 to 20: lower is better, so it is good, not a decline.
    expect(within(screen.getByTestId('trend-response_minutes')).getByTestId('change-pill').getAttribute('data-kind')).toBe('good')
    // Unknown now: a dash, never a fall to zero.
    expect(within(screen.getByTestId('trend-cycle_days')).getByTestId('change-pill')).toHaveTextContent('—')
    // Money the server did not send is not drawn.
    expect(screen.queryByTestId('trend-cpl')).toBeNull()
  })

  it('draws plain cards when the report does not compare, with a dash for null', () => {
    const data = { ...base, sales_intel: { figures: { conversion_rate: 12.5, cycle_days: null }, previous: null } }
    renderWithProviders(<Probe data={data}>{(ctx) => <SalesIntelSection ctx={ctx} />}</Probe>)
    expect(screen.getByTestId('intel-conversion_rate-value')).toHaveTextContent('12.5%')
    expect(screen.getByTestId('intel-cycle_days-value')).toHaveTextContent('—')
  })

  it('renders nothing for a section the server left out', () => {
    const { container } = renderWithProviders(<Probe data={base}>{(ctx) => <SalesIntelSection ctx={ctx} />}</Probe>)
    expect(container.querySelector('[data-testid="shared-sales-intel"]')).toBeNull()
  })

  it('the breakdown switches between source, campaign and person with chips, and offers only the figures it was sent', () => {
    const data = {
      ...base,
      sales_breakdown: {
        platform: [{ key: 'meta', label: 'meta', leads: 10, won: 2, conversion_rate: 20 }],
        campaign: [{ key: 'حملة', label: 'حملة', platform: 'meta', leads: 6, won: 1, conversion_rate: 16.7 }],
        rep: [{ key: '1', label: 'اسم طويل جدا لمندوب المبيعات في الفريق', leads: 4, won: 1, conversion_rate: 25 }],
      },
    }
    renderWithProviders(<Probe data={data}>{(ctx) => <SalesBreakdownSection ctx={ctx} />}</Probe>)

    expect(screen.getByTestId('ranked-metric-leads')).toBeInTheDocument()
    expect(screen.queryByTestId('ranked-metric-cpl')).toBeNull()
    expect(screen.queryByTestId('ranked-metric-revenue')).toBeNull()
    fireEvent.click(screen.getByTestId('sales-breakdown-by-rep'))
    expect(screen.getByTitle('اسم طويل جدا لمندوب المبيعات في الفريق')).toBeInTheDocument()
  })

  it('loss reasons show each reason with its share', () => {
    const data = { ...base, loss_reasons: { total: 4, rows: [{ key: 'price', label: 'السعر', count: 3, share: 75 }, { key: 'unspecified', label: null, count: 1, share: 25 }] } }
    renderWithProviders(<Probe data={data}>{(ctx) => <LossReasonsSection ctx={ctx} />}</Probe>)
    expect(screen.getByTestId('loss-reasons-board')).toHaveTextContent('السعر')
  })

  it('automation share keeps people, actions and tasks in separate groups and labels time saved as an estimate', () => {
    const data = {
      ...base,
      automation_share: {
        share: 50, takeover_rate: null, estimated_minutes: 8, estimate: true, assumption: { assign: 2 },
        events: { automated: 2, human: 2, failed: 1, waiting_for_person: 0 }, leads: { worked: 3, handed_to_person: 1 }, tasks: { open: 4, overdue: 1 },
      },
    }
    renderWithProviders(<Probe data={data}>{(ctx) => <AutomationShareSection ctx={ctx} />}</Probe>)

    expect(screen.getByTestId('automation-share-value')).toHaveTextContent('50%')
    // Unknown takeover is a dash, not 0%.
    expect(screen.getByTestId('automation-takeover-value')).toHaveTextContent('—')
    expect(within(screen.getByTestId('automation-group-events')).getByTestId('automation-events-automated')).toHaveTextContent('2')
    expect(within(screen.getByTestId('automation-group-leads')).getByTestId('automation-leads-worked')).toHaveTextContent('3')
    expect(within(screen.getByTestId('automation-group-tasks')).getByTestId('automation-tasks-open')).toHaveTextContent('4')
    expect(screen.getByTestId('automation-saved')).toHaveTextContent('تقدير')
    // The estimate's assumption is on the page for anyone who points at it.
    expect(screen.getByTestId('automation-saved').querySelector('[role="tooltip"]')?.textContent).toContain('2')
  })

  it('a component the owner narrowed to one figure draws only that one', () => {
    const data = { ...base, automation_share: { share: 40, estimated_minutes: null, estimate: true, assumption: {}, estimated_actions: 0 } }
    renderWithProviders(<Probe data={data}>{(ctx) => <AutomationShareSection ctx={ctx} />}</Probe>)
    expect(screen.getByTestId('automation-share-value')).toHaveTextContent('40%')
    expect(screen.queryByTestId('automation-takeover-value')).toBeNull()
    expect(screen.queryByTestId('automation-group-events')).toBeNull()
    expect(screen.getByTestId('automation-saved')).toHaveTextContent('—')
  })
})
