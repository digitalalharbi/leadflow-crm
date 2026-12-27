import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { BreakdownCross } from './BreakdownCross'

const state = vi.hoisted(() => ({ outside: 2 as number | null }))

vi.mock('@/features/breakdown', () => ({
  useBreakdownCross: () => ({
    isError: false,
    data: {
      dimension: 'platform', by: 'status', total: 12, outside: state.outside, rows: ['meta', null], cols: ['new', 'won'],
      cells: [
        { row: 'meta', col: 'new', count: 6, href: '/leads?platform%5B%5D=meta&status%5B%5D=new' },
        { row: 'meta', col: 'won', count: 1, href: '/leads?platform%5B%5D=meta&status%5B%5D=won' },
        { row: null, col: 'new', count: 3, href: null },
      ],
    },
  }),
}))

describe('breakdown cross-tab', () => {
  it('each cell with a count opens its list, an unset row is not linked, an absent pair is a dash, and what is outside is counted', () => {
    render(<MemoryRouter><BreakdownCross filters={{}} dimensions={[{ key: 'platform', label: null, kind: 'column' }, { key: 'status', label: null, kind: 'column' }]} /></MemoryRouter>)

    const cells = screen.getAllByTestId('cross-cell')
    expect(cells).toHaveLength(2)
    expect(cells[0]).toHaveAttribute('href', expect.stringContaining('status%5B%5D=new'))
    expect(screen.getByTestId('cross-cell-unlinked')).toHaveTextContent('3')
    expect(screen.getByTestId('cross-cell-empty')).toHaveTextContent('—')
    expect(screen.getByTestId('cross-outside')).toHaveTextContent('2')
  })

  it('a withheld remainder (null, for a reader outside the workspace) shows no footer and no number', () => {
    state.outside = null
    render(<MemoryRouter><BreakdownCross filters={{}} dimensions={[{ key: 'platform', label: null, kind: 'column' }, { key: 'status', label: null, kind: 'column' }]} /></MemoryRouter>)

    expect(screen.queryByTestId('cross-outside')).toBeNull()
    expect(screen.getAllByTestId('cross-cell')).toHaveLength(2)
    state.outside = 2
  })
})
