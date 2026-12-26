import { beforeEach, describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ActionCards, DecisionKpis, DecisionMetricsSection } from './DecisionBoards'
import { useReportCtx } from './ReportSections'
import type { DecisionCohort } from '@/features/decision'
import type { SharedReportData } from '@/features/reportShares'

const counts = { accepted: 10, eligible: 10, attempted: 3, reached: 2, qualified: 1, visits: 0, won: 0, attributed: 5, unattempted: 7, unattributed: 5 }
const cohort: DecisionCohort = {
  counts,
  metrics: {
    attempt_coverage: { value: 30, numerator: 3, denominator: 10, reason: null },
    visit_rate: { value: 0, numerator: 0, denominator: 10, reason: null },
    cpl: { value: null, numerator: 0, denominator: 10, reason: 'no_spend' },
  },
}

describe('decision boards', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows 30 percent coverage, a real zero as 0, and a dash with a reason for what cannot be known', () => {
    renderWithProviders(<DecisionKpis data={cohort} currency="SAR" />)
    expect(screen.getByTestId('decision-attempt_coverage-value')).toHaveTextContent('30%')
    expect(screen.getByTestId('decision-visit_rate-value')).toHaveTextContent('0%')
    expect(screen.getByTestId('decision-cpl-value')).toHaveTextContent('—')
  })

  it('does not draw money the server did not send', () => {
    renderWithProviders(<DecisionKpis data={{ ...cohort, metrics: { attempt_coverage: cohort.metrics.attempt_coverage } }} currency="SAR" />)
    expect(screen.queryByTestId('decision-cpl')).toBeNull()
    expect(screen.queryByTestId('decision-roas')).toBeNull()
  })

  it('every action card opens the Leads list under its own rule, with the count it states', () => {
    renderWithProviders(<ActionCards inventory={{ awaiting_contact: 7, overdue: 0 }} />)
    expect(screen.getByTestId('decision-action-awaiting_contact')).toHaveAttribute('href', '/leads?view=awaiting_contact')
    expect(screen.getByTestId('decision-action-awaiting_contact')).toHaveTextContent('7')
    expect(screen.getByTestId('decision-action-overdue')).toHaveTextContent('0')
  })

  it('draws the report registry section from a live or saved payload and nothing when it is absent', () => {
    const base = { report: { name: 'r', template: 'management', days: 30, from: '2026-11-20', to: '2026-12-19', generated_at: '2026-12-19T10:00:00Z', currency: 'SAR', compare: false, refresh_seconds: 60 }, sections: ['decision_metrics'], workspace: { name: null, color: null, logo_url: null } } as SharedReportData
    function Probe({ data }: { data: SharedReportData }) { return <DecisionMetricsSection ctx={useReportCtx(data)} /> }
    const { unmount } = renderWithProviders(<Probe data={{ ...base, decision_metrics: cohort }} />)
    expect(screen.getByTestId('shared-decision-metrics')).toBeInTheDocument()
    unmount()
    renderWithProviders(<Probe data={base} />)
    expect(screen.queryByTestId('shared-decision-metrics')).toBeNull()
  })
})

describe('action cards open the list they count', () => {
  it('carry the project and platform on screen into the link, so the list has the same length', async () => {
    const { ActionCards } = await import('./DecisionBoards')
    const { renderWithProviders: render } = await import('@/test/utils')
    const { screen: s } = await import('@testing-library/react')
    render(<ActionCards inventory={{ overdue: 3 }} scope={{ project_id: 'p1', platform: 'meta' }} />)
    expect(s.getByTestId('decision-action-overdue').getAttribute('href')).toBe('/leads?view=overdue&project_id=p1&platform[]=meta')
  })
})
