import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { PipelineHero } from './PipelineHero'
import type { PipelineOverviewData } from './overview'

const data = (over: Partial<PipelineOverviewData['health']> = {}, funnel?: PipelineOverviewData['funnel']): PipelineOverviewData => ({
  currency: 'SAR',
  health: { total: 500, open: 400, hot: 12, stalled: 30, won: 20, open_value: 0, won_value: 0, win_rate: null, avg_response_seconds: 7200, stalled_after_days: 7, ...over },
  funnel: funnel ?? [
    { key: 'new', count: 500, keep: null }, { key: 'contacted', count: 450, keep: 90 }, { key: 'replied', count: 150, keep: 33.3 },
    { key: 'qualified', count: 120, keep: 80 }, { key: 'won', count: 20, keep: 16.7 },
  ],
  stages: [], classification: [], hot: [], stalled: [], workload: [],
})

const client = (withKpis = false) => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 60_000 } } })
  if (withKpis) {
    qc.setQueryData(['kpis'], { kpis: [
      { key: 'hot', label: 'ساخن', formula: 'مفتوح وحرارته ساخن', source: 'LeadCounters::hot', href: '/leads?view=hot', count: 12 },
      { key: 'stalled', label: 'متوقف', formula: 'مفتوح بلا نشاط', source: 'LeadCounters::stalled', href: '/leads?view=stalled', count: 30 },
    ] })
  }
  return qc
}
const show = (d: PipelineOverviewData, withKpis = false) => render(<QueryClientProvider client={client(withKpis)}><MemoryRouter><PipelineHero data={d} /></MemoryRouter></QueryClientProvider>)

describe('the pipeline signals', () => {
  it('reads the hot and stalled lists and their definitions from the KPI registry', () => {
    show(data(), true)
    expect(screen.getByTestId('signal-hot-open')).toHaveAttribute('href', '/leads?view=hot')
    expect(screen.getByTestId('signal-stalled-open')).toHaveAttribute('href', '/leads?view=stalled')
    expect(screen.getByTestId('kpi-hint-hot')).toHaveAttribute('aria-label', 'مفتوح وحرارته ساخن')
  })

  it('names the step that loses the most, from the whole-workspace funnel, and opens the step before it', () => {
    show(data())
    expect(screen.getByTestId('signal-leak')).toHaveAttribute('data-stage', 'replied')
    expect(screen.getByTestId('kpi-leak')).toHaveTextContent('67%')
    expect(screen.getByTestId('signal-leak-open')).toHaveAttribute('href', '/leads?status[]=contacted')
  })

  it('opens the stalled list with the same filter the count uses and keeps unmeasured figures as dashes', () => {
    show(data())
    expect(screen.getByTestId('signal-stalled-open')).toHaveAttribute('href', '/leads?stalled=1')
    expect(screen.getByTestId('kpi-win-rate')).toHaveTextContent('—')
    expect(screen.getByTestId('kpi-open-value')).toHaveTextContent('—')
  })

  it('draws no leak card when the funnel is too thin to judge and nothing stuck says so', () => {
    show(data({ stalled: 0, hot: 0 }, [{ key: 'new', count: 3, keep: null }, { key: 'contacted', count: 1, keep: 33 }]))
    expect(screen.queryByTestId('signal-leak')).toBeNull()
    expect(screen.queryByTestId('signal-stalled-open')).toBeNull()
  })
})
