import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ContactCoverageBoard } from './ContactCoverageBoard'
import { coverageLink } from '@/features/contactCoverage'

const share = (numerator: number, denominator: number) => ({
  value: denominator > 0 ? Math.round((numerator / denominator) * 1000) / 10 : null,
  numerator, denominator, sample: denominator, reason: denominator > 0 ? null : 'no_eligible_leads',
})

// The spec's worked example: 100 arrive, 30 are tried, 20 are reached.
const data = {
  period: { from: '2026-12-01', to: '2026-12-25', timezone: 'Asia/Riyadh' },
  scope: { kind: 'all', project: null, owner: null, first_contact_target_minutes: 30, clock: 'wall_clock' },
  eligible: 100,
  metrics: {
    attempt_coverage: share(30, 100),
    successful_contact: share(20, 100),
    reached_of_attempted: share(20, 30),
    attempted_in_target: share(10, 100),
    without_attempt: { count: 70, denominator: 100, sample: 100 },
    first_attempt_minutes: { median: 12, p90: 95, sample: 30, reason: null },
    qualification_rate: share(10, 100), visit_rate: share(5, 100), close_rate: share(2, 100),
    reply_rate: { ...share(12, 40), window_days: 7 },
    first_reply_minutes: { median: 25, p90: 300, sample: 12, reason: null },
    unanswered: { count: 28, denominator: 40, sample: 40 },
    overdue: { count: 4 },
    follow_up_compliance: share(0, 0),
  },
  by_owner: [{
    owner: { id: 'u1', name: 'مندوب' }, leads: 100, attempted: share(30, 100), reached: share(20, 100), without_attempt: 70,
    qualification_rate: share(10, 100), visit_rate: share(5, 100), close_rate: share(2, 100),
  }],
  generated_at: '2026-12-25T10:00:00Z',
}

vi.mock('@/lib/api', () => ({ apiGet: vi.fn().mockImplementation(() => Promise.resolve(data)) }))

function mount() {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><ContactCoverageBoard filters={{ date_from: '2026-12-01', date_to: '2026-12-25' }} translateError={() => 'x'} /></MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('Contact coverage board', () => {
  it('shows 30% attempts, 20% successful contact and 70 never tried for the worked example', async () => {
    mount()
    expect(await screen.findByTestId('metric-cov-coverage')).toHaveTextContent('30')
    expect(screen.getByTestId('coverage-ring')).toHaveTextContent('20')
    expect(screen.getByTestId('coverage-legend-never')).toHaveTextContent('70')
    expect(screen.getByTestId('coverage-legend-reached')).toHaveTextContent('20')
    // Tried-but-not-reached is the difference, not a second claim.
    expect(screen.getByTestId('coverage-legend-tried')).toHaveTextContent('10')
  })

  it('shows a dash, not a zero, where there is no whole', async () => {
    mount()
    expect(await screen.findByTestId('metric-cov-followups')).toHaveTextContent('—')
  })

  it('opens the list each part counts', async () => {
    mount()
    const never = await screen.findByTestId('coverage-legend-never')
    expect(never.getAttribute('href')).toBe(coverageLink('unattempted', { from: '2026-12-01', to: '2026-12-25' }))
    expect(never.getAttribute('href')).toContain('contact=unattempted')
  })

  it('reads communication quality from the same board: reply rate, first reply and who is still waiting, each opening its list', async () => {
    mount()
    const rate = await screen.findByTestId('metric-cov-reply')
    expect(rate).toHaveTextContent('30')
    expect(rate.getAttribute('href')).toContain('contact=cohort_replied')
    expect(screen.getByTestId('metric-cov-firstreply')).toHaveTextContent('25')
    const waiting = screen.getByTestId('metric-cov-unanswered')
    expect(waiting).toHaveTextContent('28')
    expect(waiting.getAttribute('href')).toContain('contact=cohort_unanswered')
  })
})
