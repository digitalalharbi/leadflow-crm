import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { Plug } from 'lucide-react'
import { CompactList, CompactRow, DensityToggle, DetailSheet, MetricStrip, SmartTable, StatusStrip } from '@/components/ui'
import { useUi } from '@/stores/ui'

const LONG = 'اسم منصة طويل جدا جدا جدا جدا جدا جدا جدا جدا جدا جدا جدا لا ينتهي أبدا'

describe('CompactRow and StatusStrip', () => {
  it('a row is one line: the long name is clipped with the full one on hover, the action does not open the row', () => {
    const open = vi.fn()
    const act1 = vi.fn()
    render(<MemoryRouter><CompactList><CompactRow testId="r" title={LONG} subtitle="ينتظر المالك" mark="ينتظر" tone="warn" figure={12} onOpen={open} action={<button onClick={act1}>اربط</button>} /></CompactList></MemoryRouter>)
    const title = screen.getByTitle(LONG)
    expect(title.className).toContain('truncate')
    fireEvent.click(screen.getByText('اربط'))
    expect(act1).toHaveBeenCalledTimes(1)
    expect(open).not.toHaveBeenCalled()
    fireEvent.click(title)
    expect(open).toHaveBeenCalledTimes(1)
    expect(screen.getByTestId('r').dataset.tone).toBe('warn')
  })

  it('one strip says a shared state once, with the count and the names clipped', () => {
    const open = vi.fn()
    render(<StatusStrip testId="s" icon={Plug} label="تنتظر المالك" count={9} detail="ميتا، تيك توك، قوقل" onOpen={open} />)
    expect(screen.getByRole('status').textContent).toContain('9')
    fireEvent.click(screen.getByText('تنتظر المالك'))
    expect(open).toHaveBeenCalled()
  })
})

describe('MetricStrip', () => {
  it('shows an absent figure as a dash, never a zero, and a figure with a link leads to its list', () => {
    render(<MemoryRouter><MetricStrip items={[{ key: 'a', label: 'متصلة', value: 3, href: '/leads?x=1' }, { key: 'b', label: 'وصل', value: null }, { key: 'c', label: 'صفر', value: 0 }]} /></MemoryRouter>)
    expect(within(screen.getByTestId('metric-b')).getByText('—')).toBeTruthy()
    expect(within(screen.getByTestId('metric-c')).getByText('0')).toBeTruthy()
    expect(screen.getByTestId('metric-a').getAttribute('href')).toBe('/leads?x=1')
  })
})

describe('SmartTable', () => {
  type Row = { id: string; name: string; n: number | null }
  const rows: Row[] = [{ id: '1', name: 'بيتا', n: 5 }, { id: '2', name: 'ألفا', n: null }, { id: '3', name: 'جاما', n: 9 }]
  const columns = [
    { key: 'name', label: 'الاسم', render: (r: Row) => r.name, sort: (r: Row) => r.name },
    { key: 'n', label: 'العدد', render: (r: Row) => r.n ?? '—', sort: (r: Row) => r.n, align: 'end' as const, hideBelow: 'sm' as const },
  ]
  const order = () => screen.getAllByTestId(/^row-/).map((tr) => tr.getAttribute('data-testid'))

  it('sorts on the header with absent values last either way, searches the rows and opens a row', () => {
    const open = vi.fn()
    render(<SmartTable rows={rows} columns={columns} rowKey={(r) => r.id} onOpen={open} searchText={(r) => r.name} />)
    fireEvent.click(screen.getByTestId('sort-n'))
    expect(order()).toEqual(['row-1', 'row-3', 'row-2'])
    fireEvent.click(screen.getByTestId('sort-n'))
    expect(order()).toEqual(['row-3', 'row-1', 'row-2'])
    fireEvent.change(screen.getByTestId('smart-search'), { target: { value: 'جام' } })
    expect(order()).toEqual(['row-3'])
    fireEvent.click(screen.getByTestId('row-3'))
    expect(open).toHaveBeenCalledWith(rows[2])
    fireEvent.change(screen.getByTestId('smart-search'), { target: { value: 'zzz' } })
    expect(screen.getByTestId('smart-empty')).toBeTruthy()
  })

  it('the column that leaves on a narrow screen is marked, so the table never scrolls sideways', () => {
    const { container } = render(<SmartTable rows={rows} columns={columns} rowKey={(r) => r.id} />)
    expect(container.querySelectorAll('th')[1].className).toContain('max-sm:hidden')
    expect(container.querySelector('table')?.className).toContain('table-fixed')
  })
})

describe('density', () => {
  beforeEach(() => { localStorage.clear(); document.documentElement.removeAttribute('data-density'); useUi.setState({ density: 'compact' }) })

  it('compact is the default and the choice is written on the root and remembered', () => {
    render(<DensityToggle />)
    expect(screen.getByTestId('density-compact').getAttribute('aria-pressed')).toBe('true')
    act(() => { fireEvent.click(screen.getByTestId('density-comfortable')) })
    expect(document.documentElement.dataset.density).toBe('comfortable')
    expect(localStorage.getItem('mohtam.density')).toBe('comfortable')
    expect(screen.getByTestId('density-comfortable').getAttribute('aria-pressed')).toBe('true')
  })
})

describe('DetailSheet', () => {
  it('opens the detail with its title and actions and closes on request', () => {
    const close = vi.fn()
    render(<DetailSheet open onClose={close} title="ميتا" actions={<button>افصل</button>}><p>تفاصيل</p></DetailSheet>)
    expect(screen.getByText('تفاصيل')).toBeTruthy()
    expect(screen.getByText('افصل')).toBeTruthy()
    fireEvent.keyDown(document, { key: 'Escape' })
    expect(close).toHaveBeenCalled()
  })
})
