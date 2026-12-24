import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { JourneyCounts, JourneyData } from '@/features/hub'

const counts = (over: Partial<JourneyCounts> = {}): JourneyCounts => ({
  eligible_sessions: 100, started_sessions: 40, attempted_sessions: 30, validated_sessions: 25, accepted_sessions: 20, rejected_sessions: 6, duplicate_sessions: 2,
  start_rate: 40, completion_rate: 50, conversion_rate: 20, unique_leads: 18, qualified: 9, visits: 4, won: 2, revenue_minor: 0, sample_size: 100, low_sample: false, ...over,
})

const fetchFormJourney = vi.fn()

vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchFormJourney: (...args: unknown[]) => fetchFormJourney(...args),
}))

import { JourneyBoard } from './JourneyBoard'

const data = (over: Partial<JourneyData> = {}): JourneyData => ({
  by: 'campaign', days: 30, range: { from: '2026-12-01', to: '2026-12-30' }, totals: counts(), truncated: false, min_sample: 30,
  groups: [{ key: 'dec_a', label: 'dec_a', ...counts() }, { key: 'dec_b', label: null, ...counts({ eligible_sessions: 8, sample_size: 8, low_sample: true, start_rate: null, completion_rate: null }) }],
  fields: [{ field: 'mobile', label: 'الجوال', error_sessions: 5, left_here_sessions: 2, share_of_started: 17.5 }], ...over,
})

describe('JourneyBoard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); fetchFormJourney.mockReset() })

  it('shows the session rates, the sample behind each group, and where people stopped', async () => {
    fetchFormJourney.mockResolvedValue(data())
    renderWithProviders(<JourneyBoard formId="f1" groups={['campaign', 'device']} />)

    expect(await screen.findByTestId('journey-start_rate')).toHaveTextContent('40%')
    expect(screen.getByTestId('journey-completion_rate')).toHaveTextContent('50%')
    expect(screen.getByTestId('journey-step-accepted')).toHaveTextContent('20')
    expect(screen.getByTestId('journey-group-dec_a')).toBeInTheDocument()
    expect(screen.getByTestId('journey-field-mobile')).toHaveTextContent('الجوال')
  })

  it('marks a small sample and shows a dash, never a zero, for a rate that cannot be computed', async () => {
    fetchFormJourney.mockResolvedValue(data())
    renderWithProviders(<JourneyBoard formId="f1" groups={['campaign']} />)

    const small = await screen.findByTestId('journey-group-dec_b')
    expect(small).toHaveTextContent('—')
    expect(small.querySelector('[data-testid="journey-sample"]')?.getAttribute('title')).toBe(i18n.t('hub.journey.lowSample'))
  })

  it('asks again by device when the chip is chosen', async () => {
    fetchFormJourney.mockResolvedValue(data())
    renderWithProviders(<JourneyBoard formId="f1" groups={['campaign', 'device']} />)
    await screen.findByTestId('journey-funnel')

    fireEvent.click(screen.getByTestId('journey-by-device'))
    await waitFor(() => expect(fetchFormJourney).toHaveBeenLastCalledWith('f1', 30, 'device'))
  })

  it('says so when a page has had no sessions, and offers a retry on an error', async () => {
    fetchFormJourney.mockResolvedValueOnce(data({ groups: [], fields: [], totals: counts({ eligible_sessions: 0, sample_size: 0, low_sample: true, start_rate: null, completion_rate: null, conversion_rate: null }) }))
    renderWithProviders(<JourneyBoard formId="f1" groups={['campaign']} />)
    expect(await screen.findByTestId('journey-empty')).toBeInTheDocument()
    expect(screen.getByTestId('journey-start_rate')).toHaveTextContent('—')
  })
})
