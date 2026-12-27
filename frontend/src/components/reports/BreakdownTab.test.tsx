import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { BreakdownRows, BreakdownTab } from './BreakdownTab'
import type { BreakdownData } from '@/features/breakdown'

const { state } = vi.hoisted((): { state: { dimension: string; data: BreakdownData } } => ({
  state: { dimension: '', data: {
    dimension: 'cf:rooms', total: 10,
    rows: [
      { value: null, count: 4, share: 40, href: null },
      { value: 'ثلاث غرف', count: 5, share: 50, href: '/leads?cf%5Brooms%5D%5B%5D=%D8%AB&date_from=2026-12-01' },
      { value: 'غرفتين', count: 1, share: 10, href: '/leads?cf%5Brooms%5D%5B%5D=x' },
    ],
    dimensions: [{ key: 'platform', label: null, kind: 'column' }, { key: 'cf:rooms', label: 'عدد الغرف', kind: 'field' }],
  } },
}))

vi.mock('@/features/breakdown', () => ({ useBreakdown: (dimension: string) => { state.dimension = dimension; return { data: state.data, isError: false, refetch: vi.fn() } } }))

describe('breakdown board', () => {
  it('shows a chip per dimension, each value opens its list, and leads with no value are last, linkless and not folded in', () => {
    render(<MemoryRouter><BreakdownTab filters={{ date_from: '2026-12-01' }} /></MemoryRouter>)

    expect(screen.getByTestId('breakdown-dimension-cf:rooms')).toHaveTextContent('عدد الغرف')
    const rows = screen.getAllByTestId('breakdown-row')
    expect(rows).toHaveLength(2)
    expect(rows[0]).toHaveAttribute('href', expect.stringContaining('date_from=2026-12-01'))
    expect(rows[0]).toHaveTextContent('ثلاث غرف')
    expect(screen.getByTestId('breakdown-row-unset')).toHaveTextContent('4')
    expect(screen.getByTestId('breakdown-row-unset').tagName).not.toBe('A')

    fireEvent.click(screen.getByTestId('breakdown-dimension-cf:rooms'))
    expect(state.dimension).toBe('cf:rooms')
  })

  it('the full panel shows a card per dimension, each row opening its list, the unset row last and linkless', () => {
    render(<MemoryRouter><BreakdownTab filters={{}} /></MemoryRouter>)
    fireEvent.click(screen.getByTestId('breakdown-view-panel'))
    expect(screen.getByTestId('breakdown-card-platform')).toBeInTheDocument()
    const card = screen.getByTestId('breakdown-card-cf:rooms')
    const links = card.querySelectorAll('[data-testid="breakdown-panel-row"]')
    expect(links).toHaveLength(2)
    expect(links[0]).toHaveAttribute('href', expect.stringContaining('/leads?'))
    expect(card.textContent?.indexOf('لم يُحدَّد')).toBeGreaterThan(card.textContent?.indexOf('غرفتين') ?? 0)
  })
})

describe('breakdown rows with a previous period', () => {
  it('shows the earlier count beside a value, and a dash (not a zero) when nothing carried it then', () => {
    render(<MemoryRouter><BreakdownRows dimension="status" rows={[{ value: 'new', count: 2, share: 67, previous: 1 }, { value: 'won', count: 1, share: 33, previous: null }]} /></MemoryRouter>)

    const previous = screen.getAllByTestId('breakdown-previous')
    expect(previous[0]).toHaveTextContent('1')
    expect(previous[1]).toHaveTextContent('—')
    expect(previous[1]).not.toHaveTextContent('0')
  })

  it('shows a record by its name while the row still opens its list by id', () => {
    state.data = { ...state.data, dimension: 'owner', rows: [{ value: 'uuid-1', label: 'مندوب المبيعات', count: 3, share: 100, href: '/leads?assigned_to=uuid-1' }] }
    render(<MemoryRouter><BreakdownTab filters={{}} /></MemoryRouter>)
    expect(screen.getByTestId('breakdown-row')).toHaveTextContent('مندوب المبيعات')
    expect(screen.getByTestId('breakdown-row')).toHaveAttribute('href', '/leads?assigned_to=uuid-1')
  })

  it('the full panel names a person or an ad by its label while each row opens its list by id', () => {
    state.data = { ...state.data, dimension: 'ad', rows: [{ value: 'uuid-9', label: 'إعلان الربيع', count: 4, share: 100, href: '/leads?ad_ref=uuid-9' }], dimensions: [{ key: 'ad', label: null, kind: 'record' }] }
    render(<MemoryRouter><BreakdownTab filters={{}} /></MemoryRouter>)
    fireEvent.click(screen.getByTestId('breakdown-view-panel'))
    const row = screen.getByTestId('breakdown-card-ad').querySelector('[data-testid="breakdown-panel-row"]')
    expect(row).toHaveTextContent('إعلان الربيع')
    expect(row).toHaveAttribute('href', '/leads?ad_ref=uuid-9')
  })

  it('says in words what came of the call and how the customer was tried, not the stored key', async () => {
    const i18n = (await import('@/i18n')).default
    await i18n.changeLanguage('ar')
    render(<MemoryRouter><BreakdownRows dimension="attempt_result" rows={[{ value: 'no_answer', count: 3, share: 75, href: '/leads?attempt_result%5B%5D=no_answer' }, { value: 'reached', count: 1, share: 25, href: '/leads?attempt_result%5B%5D=reached' }]} /></MemoryRouter>)

    expect(screen.getAllByTestId('breakdown-row')[0]).toHaveTextContent('ما رد')
    expect(screen.getAllByTestId('breakdown-row')[1]).toHaveTextContent('رد')
    expect(screen.getAllByTestId('breakdown-row')[0]).toHaveAttribute('href', expect.stringContaining('attempt_result'))
  })
})
