import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { ForecastBoard } from './ForecastBoard'
import { ValueSheet } from './ValueSheet'
import { WinLossBoard } from './WinLossBoard'
import { nudgeTimes } from './StalledSheet'
import type { ForecastStageData, PipelineForecastData, WinLossData } from '@/features/pipelineForecast'

const save = vi.fn().mockResolvedValue({ id: 'x', expected_value: 50000 })
vi.mock('@/features/pipelineForecast', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/pipelineForecast')>()),
  setExpectedValue: (...args: unknown[]) => save(...args),
}))

const stage = (status: ForecastStageData['status'], over: Partial<ForecastStageData> = {}): ForecastStageData => ({
  status, count: 3, valued: 0, stage_value: null, probability: null, probability_source: null, weighted_value: null, avg_age_days: 2, stalled: 0, stalled_leads: [], ...over,
})

const forecast = (stages: ForecastStageData[], totals: Partial<PipelineForecastData['totals']> = {}): PipelineForecastData => ({
  stages,
  totals: { count: 9, valued: 0, pipeline_value: null, weighted_value: null, weighted_complete: false, stalled: 0, ...totals },
  stalled_after_days: 3, min_sample: 10, currency: 'SAR', configured: {},
})

describe('ForecastBoard', () => {
  it('shows a dash where no value was entered, never zero', () => {
    renderWithProviders(<ForecastBoard canConfigure={false} onStalled={() => {}} data={forecast([stage('new'), stage('qualified', { valued: 2, stage_value: 120000, probability: 25, probability_source: 'workspace', weighted_value: 30000 })], { pipeline_value: 120000, weighted_value: 30000, weighted_complete: false })} />)

    expect(screen.getByTestId('forecast-value-new').textContent).toBe('—')
    expect(screen.getByTestId('forecast-weighted-new').textContent).toBe('—')
    expect(screen.getByTestId('forecast-chance-new').textContent).toBe('—')
    expect(screen.getByTestId('forecast-value-qualified').textContent).not.toBe('—')
    expect(screen.getByTestId('forecast-chance-qualified').textContent).toBe('25%')
    expect(screen.queryByTestId('forecast-configure')).toBeNull()
  })

  it('opens the stalled sheet of a stage and offers the chance editor only to who may configure', () => {
    const onStalled = vi.fn()
    const stalled = stage('contacted', { stalled: 2 })
    renderWithProviders(<ForecastBoard canConfigure onStalled={onStalled} data={forecast([stalled])} />)

    fireEvent.click(screen.getByTestId('forecast-stalled-contacted'))
    expect(onStalled).toHaveBeenCalledWith(stalled)
    expect(screen.getByTestId('forecast-configure')).toBeTruthy()
  })
})

describe('ValueSheet', () => {
  it('builds an amount from chips and the number pad and saves it', async () => {
    renderWithProviders(<ValueSheet lead={{ id: 'abc', name: 'عميل', value: null }} currency="SAR" onClose={() => {}} />)

    expect(screen.getByTestId('value-display').textContent).toBe('—')
    expect((screen.getByTestId('value-save') as HTMLButtonElement).disabled).toBe(true)

    fireEvent.click(screen.getByTestId('value-key-0')) // a leading zero is ignored
    expect(screen.getByTestId('value-display').textContent).toBe('—')

    fireEvent.click(screen.getByTestId('value-key-5'))
    fireEvent.click(screen.getByTestId('value-key-000'))
    expect(screen.getByTestId('value-display').textContent).toContain('5,000')

    fireEvent.click(screen.getByTestId('value-preset-50000'))
    expect(screen.getByTestId('value-display').textContent).toContain('50,000')

    fireEvent.click(screen.getByTestId('value-key-back'))
    expect(screen.getByTestId('value-display').textContent).toContain('5,000')

    fireEvent.click(screen.getByTestId('value-save'))
    await waitFor(() => expect(save).toHaveBeenCalledWith('abc', 5000))
  })

  it('offers removing a value only when there is one', () => {
    const { unmount } = renderWithProviders(<ValueSheet lead={{ id: 'a', name: 'x', value: null }} currency="SAR" onClose={() => {}} />)
    expect(screen.queryByTestId('value-remove')).toBeNull()
    unmount()
    renderWithProviders(<ValueSheet lead={{ id: 'a', name: 'x', value: 75000 }} currency="SAR" onClose={() => {}} />)
    expect(screen.getByTestId('value-remove')).toBeTruthy()
  })
})

describe('WinLossBoard', () => {
  const data: WinLossData = {
    closed: { won: 2, lost: 4, win_rate: 33.3 },
    source: [{ key: 'meta', label: 'meta', won: 2, lost: 1, closed: 3, win_rate: 66.7 }],
    campaign: [], owner: [],
    reason: { total: 3, rows: [{ key: 'price', label: 'السعر مرتفع', count: 3, share: 100 }] },
  }

  it('ranks a group by its own win rate and links to the leads it counted', () => {
    renderWithProviders(<WinLossBoard data={data} />)

    expect(screen.getByTestId('win-loss-rate').textContent).toBe('33.3%')
    expect(screen.getByTestId('ranked-link-meta').getAttribute('href')).toBe('/leads?status[]=won&platform[]=meta')

    fireEvent.click(screen.getByTestId('win-loss-by-reason'))
    expect(screen.getByTestId('ranked-link-price').getAttribute('href')).toBe('/leads?status[]=lost&lost_reason[]=price')
  })
})

describe('nudgeTimes', () => {
  it('offers an hour, this evening while it is ahead, and tomorrow morning', () => {
    const morning = nudgeTimes(new Date(2026, 11, 23, 9, 0))
    expect(morning.map((t) => t.key)).toEqual(['hour', 'evening', 'tomorrow'])

    const late = nudgeTimes(new Date(2026, 11, 23, 17, 45))
    expect(late.map((t) => t.key)).toEqual(['hour', 'tomorrow'])
    expect(late[1].at.getDate()).toBe(24)
    expect(late[1].at.getHours()).toBe(9)
  })
})
