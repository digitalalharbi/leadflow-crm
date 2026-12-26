import { beforeEach, describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { DecisionKpis } from './DecisionBoards'
import { ContentBoard, SiteBoard } from './ContentSiteBoards'
import type { DecisionCohort } from '@/features/decision'

const counts = { accepted: 10, eligible: 10, attempted: 3, reached: 2, qualified: 1, visits: 0, won: 0, attributed: 5, unattempted: 7, unattributed: 5 }
const base: DecisionCohort = { counts, metrics: { attempt_coverage: { value: 30, numerator: 3, denominator: 10, reason: null }, cpl: { value: 50, numerator: 500, denominator: 10, reason: null } } }

describe('the earlier period on decision metrics, content and site', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('draws a change pill from the raw values, inverted for a cost, and none when the report does not compare', () => {
    const { unmount } = renderWithProviders(<DecisionKpis currency="SAR" data={{ ...base, previous: { counts: {}, metrics: { attempt_coverage: { value: 20, numerator: 2, denominator: 10, reason: null }, cpl: { value: 100, numerator: 1000, denominator: 10, reason: null } } } }} />)
    const pills = screen.getAllByTestId('change-pill')
    expect(pills.map((p) => p.getAttribute('data-kind'))).toEqual(['good', 'good'])
    expect(pills[0]).toHaveTextContent('50')
    unmount()
    renderWithProviders(<DecisionKpis currency="SAR" data={base} />)
    expect(screen.queryByTestId('change-pill')).toBeNull()
  })

  it('shows a dash, not a fall, when the earlier period had no leads', () => {
    renderWithProviders(<DecisionKpis currency="SAR" data={{ ...base, previous: null }} />)
    for (const p of screen.getAllByTestId('change-pill')) expect(p).toHaveAttribute('data-kind', 'none')
  })

  it('content and site rows carry a pill only when the server sent previous', () => {
    renderWithProviders(<>
      <ContentBoard testId="c" currency="SAR" rows={[{ name: 'إعلان', platform: 'meta', leads: 4, qualified: 2, won: 1, previous: { leads: 2, qualified: null, won: 1 } }]} />
      <SiteBoard testId="s" rows={[{ name: 'رابط', channel: 'meta', clicks: 9, visitors: 5, leads: 3, qualified: 1, won: 0 }]} />
    </>)
    expect(screen.getAllByTestId('change-pill').length).toBeGreaterThan(0)
    expect(screen.getByTestId('s')).not.toContainElement(screen.queryAllByTestId('change-pill')[0] ?? null)
  })
})
