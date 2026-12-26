import { describe, expect, it, beforeEach } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { biggestLeak, changeKind, formatChange, overallRate, pctChange, rankRows, shareOf, stepRates, percentOf, barWidth } from './boardMath'
import { FunnelBoard, RankedRingBoard, TrendsBoard, FilterChips } from './index'

describe('boardMath', () => {
  it('works the change from raw values, rounding only for display', () => {
    // 1 -> 1.004 is +0.4%: it must not become "+1%" through an early round of the inputs.
    expect(pctChange(1.004, 1)).toBeCloseTo(0.4, 5)
    expect(formatChange(pctChange(1.004, 1))).toBe('0%')
    expect(formatChange(pctChange(1235, 1000))).toBe('+24%')
    expect(formatChange(pctChange(80, 100))).toBe('−20%')
  })

  it('never turns absent data into zero or a decline', () => {
    expect(pctChange(null, 10)).toBeNull()
    expect(pctChange(10, undefined)).toBeNull()
    expect(pctChange(5, 0)).toBeNull()
    expect(pctChange(0, 0)).toBe(0)
    expect(formatChange(null)).toBe('—')
    expect(changeKind(null)).toBe('none')
  })

  it('treats lower as better when inverted', () => {
    expect(changeKind(-10, true)).toBe('good')
    expect(changeKind(10, true)).toBe('bad')
    expect(changeKind(10)).toBe('good')
    expect(changeKind(0.2)).toBe('flat')
  })

  it('finds the overall rate and the biggest leak by share lost', () => {
    const stages = [{ key: 'a', count: 1000 }, { key: 'b', count: 500 }, { key: 'c', count: 100 }, { key: 'd', count: 90 }]
    expect(overallRate(stages)).toBe(9)
    expect(biggestLeak(stages)).toMatchObject({ index: 2, lost: 400 })
    expect(stepRates(stages)[1]).toBe(50)
    expect(biggestLeak([{ key: 'a', count: 5 }, { key: 'b', count: 5 }])).toBeNull()
    expect(overallRate([{ key: 'a', count: 0 }, { key: 'b', count: 0 }])).toBeNull()
    expect(overallRate([{ key: 'a', count: 3 }, { key: 'b', count: null }])).toBeNull()
  })

  it('sorts absent values last in either direction and filters by name', () => {
    const rows = [
      { key: 'x', label: 'Alpha', values: { n: 1 } }, { key: 'y', label: 'Beta', values: { n: null } }, { key: 'z', label: 'Gamma', values: { n: 9 } },
    ]
    expect(rankRows(rows, { metric: 'n', sort: 'value', dir: 'desc' }).map((r) => r.key)).toEqual(['z', 'x', 'y'])
    expect(rankRows(rows, { metric: 'n', sort: 'value', dir: 'asc' }).map((r) => r.key)).toEqual(['x', 'z', 'y'])
    expect(rankRows(rows, { metric: 'n', sort: 'name', dir: 'asc', query: 'amm' }).map((r) => r.key)).toEqual(['z'])
    expect(shareOf(null, 10)).toBeNull()
    expect(shareOf(5, 0)).toBeNull()
  })
})

const LONG = 'حملة-طويلة-جدا-'.repeat(12)

describe('FunnelBoard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('leads with the overall rate and the biggest leak, and opens a stage', () => {
    renderWithProviders(<FunnelBoard stages={[{ key: 'leads', label: 'عملاء', count: 1000 }, { key: 'won', label: 'صفقات', count: 100, cost: '50 ر.س' }]} />)
    expect(within(screen.getByTestId('funnel-overall')).getByText('10%')).toBeInTheDocument()
    expect(within(screen.getByTestId('funnel-leak')).getByText('90%')).toBeInTheDocument()
    fireEvent.click(within(screen.getByTestId('funnel-stage-won')).getByRole('button'))
    expect(within(screen.getByTestId('funnel-detail')).getByText('50 ر.س')).toBeInTheDocument()
  })

  it('shows a dash, not a leak, when nothing was lost or nothing arrived', () => {
    renderWithProviders(<FunnelBoard stages={[{ key: 'a', label: 'a', count: 0 }, { key: 'b', label: 'b', count: 0 }]} />)
    expect(screen.getByTestId('funnel-empty')).toBeInTheDocument()
    expect(within(screen.getByTestId('funnel-leak')).getByText('—')).toBeInTheDocument()
  })

  it('still draws the stages when only the first is zero, with no invented rate', () => {
    renderWithProviders(<FunnelBoard stages={[{ key: 'click', label: 'نقرات', count: 0 }, { key: 'submit', label: 'إرسال', count: 1 }]} />)
    expect(screen.queryByTestId('funnel-empty')).not.toBeInTheDocument()
    expect(screen.getByTestId('funnel-submit-count')).toHaveTextContent(/^(1|١)$/)
    expect(within(screen.getByTestId('funnel-overall')).getByText('—')).toBeInTheDocument()
  })

  it('clips a long stage name with the full name on hover, and formats large numbers', () => {
    renderWithProviders(<FunnelBoard stages={[{ key: 'a', label: LONG, count: 1234567 }, { key: 'b', label: 'b', count: 1 }]} />)
    const name = screen.getAllByTitle(LONG)[0]
    expect(name.className).toContain('truncate')
    expect(screen.getByText(/1.?234.?567/)).toBeInTheDocument()
  })

  it('source marks toggle through the callback', () => {
    const picked: string[] = []
    renderWithProviders(<FunnelBoard stages={[{ key: 'a', label: 'a', count: 2 }, { key: 'b', label: 'b', count: 1 }]} sources={[{ key: 'meta', label: 'ميتا', color: 'red', count: 2 }]} onSourceChange={(k) => picked.push(k)} />)
    fireEvent.click(screen.getByTitle('ميتا'))
    expect(picked).toEqual(['meta'])
  })
})

describe('RankedRingBoard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })
  const metrics = [{ key: 'leads', label: 'عملاء', format: (v: number) => String(v) }, { key: 'spend', label: 'إنفاق', format: (v: number) => `${v}$` }]
  const rows = [
    { key: 'a', label: 'ميتا', color: 'red', values: { leads: 30, spend: null } },
    { key: 'b', label: 'سناب', color: 'blue', values: { leads: 10, spend: 500 } },
    { key: 'c', label: LONG, color: 'green', values: { leads: 0, spend: 100 } },
  ]

  it('switches metric, keeps absent values as a dash, and never draws them in the ring', () => {
    renderWithProviders(<RankedRingBoard rows={rows} metrics={metrics} />)
    expect(screen.getByTestId('ranked-arc-a')).toBeInTheDocument()
    expect(screen.queryByTestId('ranked-arc-c')).toBeNull()
    fireEvent.click(screen.getByTestId('ranked-metric-spend'))
    expect(screen.queryByTestId('ranked-arc-a')).toBeNull()
    expect(within(screen.getByTestId('ranked-row-a')).getByText('—')).toBeInTheDocument()
    expect(screen.getByTestId('ranked-total')).toHaveTextContent('600$')
  })

  it('clips long names, sorts on the header and shows no list when empty', () => {
    renderWithProviders(<RankedRingBoard rows={rows} metrics={metrics} />)
    expect(screen.getAllByTitle(LONG)[0]).toBeInTheDocument()
    const order = () => screen.getAllByTestId(/ranked-row-/).map((el) => el.getAttribute('data-testid'))
    expect(order()[0]).toBe('ranked-row-a')
    fireEvent.click(screen.getByTestId('ranked-sort-value'))
    expect(order()[0]).toBe('ranked-row-c')
  })

  it('searches and folds the tail behind a chip when there are many rows', () => {
    const many = Array.from({ length: 12 }, (_, i) => ({ key: `k${i}`, label: `صف ${i}`, color: 'red', values: { leads: i + 1 } }))
    renderWithProviders(<RankedRingBoard rows={many} metrics={[metrics[0]]} limit={5} />)
    expect(screen.getAllByTestId(/ranked-row-/)).toHaveLength(5)
    fireEvent.click(screen.getByTestId('ranked-more'))
    expect(screen.getAllByTestId(/ranked-row-/)).toHaveLength(12)
    fireEvent.change(screen.getByTestId('ranked-search'), { target: { value: 'صف 11' } })
    expect(screen.getAllByTestId(/ranked-row-/)).toHaveLength(1)
  })
})

describe('TrendsBoard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })
  const fmt = (v: number) => String(v)
  const rows = [
    { key: 'leads', label: 'عملاء', current: 120, previous: 100, format: fmt },
    { key: 'cpl', label: 'تكلفة', current: 12, previous: 10, format: fmt, invert: true },
    { key: 'won', label: 'صفقات', current: 5, previous: null, format: fmt },
    { key: 'visits', label: LONG, current: null, previous: 4, format: fmt },
  ]

  it('colours by direction, inverts cost, and shows a dash when there is nothing to compare', () => {
    renderWithProviders(<TrendsBoard rows={rows} currentLabel="a" previousLabel="b" />)
    const kind = (key: string) => within(screen.getByTestId(`trend-${key}`)).getByTestId('change-pill').getAttribute('data-kind')
    expect(kind('leads')).toBe('good')
    expect(kind('cpl')).toBe('bad')
    expect(kind('won')).toBe('none')
    expect(within(screen.getByTestId('trend-won')).getByTestId('change-pill')).toHaveTextContent('—')
    expect(screen.getByTestId('trend-visits-now')).toHaveTextContent('—')
    expect(screen.getByTestId('trend-leads')).toHaveTextContent('+20%')
  })

  it('filters to what declined and sorts by the size of the change', () => {
    renderWithProviders(<TrendsBoard rows={rows} currentLabel="a" previousLabel="b" />)
    fireEvent.click(screen.getByTestId('trends-filter-bad'))
    expect(screen.getAllByTestId(/^trend-[a-z]+$/)).toHaveLength(1)
    fireEvent.click(screen.getByTestId('trends-filter-all'))
    fireEvent.click(screen.getByTestId('trends-sort'))
    expect(screen.getAllByTestId(/^trend-[a-z]+$/)[0]).toHaveAttribute('data-testid', 'trend-leads')
  })

  it('clips a long label', () => {
    renderWithProviders(<TrendsBoard rows={rows} currentLabel="a" previousLabel="b" />)
    expect(screen.getAllByTitle(LONG)[0].className).toContain('truncate')
  })
})

describe('FilterChips', () => {
  it('is a set of options, toggles back to all, and never a select', () => {
    const seen: string[] = []
    const { container } = renderWithProviders(<FilterChips label="المنصة" allLabel="الكل" options={[{ key: 'meta', label: 'ميتا' }]} value="meta" onChange={(k) => seen.push(k)} testId="f" />)
    expect(container.querySelector('select')).toBeNull()
    fireEvent.click(screen.getByTestId('f-meta'))
    fireEvent.click(screen.getByTestId('f-all'))
    expect(seen).toEqual(['', ''])
  })
})

describe('boardMath percent helpers (the one place a screen may turn a part and a total into a percent)', () => {
  it('percentOf is absent, never zero, when there is nothing to divide by', () => {
    expect(percentOf(3, 12)).toBe(25)
    expect(percentOf(0, 12)).toBe(0)
    expect(percentOf(3, 0)).toBeNull()
    expect(percentOf(null, 12)).toBeNull()
    expect(percentOf(3, null)).toBeNull()
  })

  it('barWidth stays inside the bar and a non-zero value never vanishes', () => {
    expect(barWidth(5, 10)).toBe(50)
    expect(barWidth(50, 10)).toBe(100)
    expect(barWidth(1, 1000, 6)).toBe(6)
    expect(barWidth(0, 10, 6)).toBe(0)
    expect(barWidth(undefined, 10)).toBe(0)
    expect(barWidth(5, 0)).toBe(0)
  })
})

describe('the period before, on the funnel and the ring', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('draws a change pill per funnel stage only when the page compares, and a dash where nothing was counted before', () => {
    const { rerender } = renderWithProviders(<FunnelBoard stages={[{ key: 'a', label: 'أ', count: 100 }, { key: 'b', label: 'ب', count: 50 }]} />)
    expect(screen.queryAllByTestId('change-pill')).toHaveLength(0)
    rerender(<FunnelBoard stages={[{ key: 'a', label: 'أ', count: 100, previous: 80 }, { key: 'b', label: 'ب', count: 50, previous: null }]} />)
    const pills = screen.getAllByTestId('change-pill')
    expect(pills).toHaveLength(2)
    expect(pills[0]).toHaveTextContent('+25%')
    expect(pills[1]).toHaveAttribute('data-kind', 'none')
    expect(pills[1]).toHaveTextContent('—')
  })

  it('the ring rows carry their change for the chosen metric, a dash when the value was absent before', () => {
    const rows = [
      { key: 'x', label: 'س', color: '#111', values: { leads: 30 }, previous: { leads: 20 } },
      { key: 'y', label: 'ص', color: '#222', values: { leads: 10 }, previous: { leads: null } },
    ]
    renderWithProviders(<RankedRingBoard rows={rows} metrics={[{ key: 'leads', label: 'عملاء', format: (v) => String(v) }]} />)
    const pills = screen.getAllByTestId('change-pill')
    expect(pills[0]).toHaveTextContent('+50%')
    expect(pills[1]).toHaveAttribute('data-kind', 'none')
  })

  it('a cost that fell is the good direction, a count that fell is not', () => {
    const rows = [{ key: 'x', label: 'س', color: '#111', values: { leads: 5, cpl: 8 }, previous: { leads: 10, cpl: 10 } }]
    const metrics = [{ key: 'leads', label: 'عملاء', format: (v: number) => String(v) }, { key: 'cpl', label: 'تكلفة', format: (v: number) => String(v), additive: false, lowerIsBetter: true }]
    renderWithProviders(<RankedRingBoard rows={rows} metrics={metrics} />)
    expect(screen.getByTestId('change-pill').getAttribute('data-kind')).toBe('bad')
    fireEvent.click(screen.getByTestId('ranked-metric-cpl'))
    expect(screen.getByTestId('change-pill').getAttribute('data-kind')).toBe('good')
  })
})
