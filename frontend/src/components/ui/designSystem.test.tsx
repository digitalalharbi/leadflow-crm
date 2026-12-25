import { render, screen, fireEvent } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { AlertTriangle } from 'lucide-react'
import { BoardCard, BoardGrid, EmptyState, MetricPill, Sheet, StatusMark } from '@/components/ui'
import { PlatformChips } from '@/components/ui/PlatformChips'

const LONG = 'اسم طويل جدا جدا جدا جدا جدا جدا جدا جدا جدا جدا جدا جدا لحملة لا تنتهي أبدا'

describe('BoardCard', () => {
  it('draws head, what box, arrow, decision box and foot, clipping a long name with the full one on hover', () => {
    render(<BoardCard title={LONG} figure={7} tone="warn" icon={AlertTriangle} share={40} what="ضاعت الرسائل" decision="اربط الرقم" foot={<button>افتح</button>} meta="المدير" rtl testId="c" />)
    const card = screen.getByTestId('c')
    expect(card.dataset.tone).toBe('warn')
    expect(card.className).toContain('h-full')
    const title = screen.getByRole('heading')
    expect(title.className).toContain('truncate')
    expect(title.getAttribute('title')).toBe(LONG)
    expect(card.querySelector('[data-part="what"]')?.textContent).toContain('ضاعت الرسائل')
    expect(card.querySelector('[data-part="decision"]')?.textContent).toContain('اربط الرقم')
    expect(screen.getByText('افتح')).toBeTruthy()
  })

  it('shows no bar when there is no base to measure from, and never a zero it was not given', () => {
    const { container } = render(<BoardCard title="x" share={null} what="a" decision="b" />)
    expect(container.querySelector('[style*="width"]')).toBeNull()
    expect(container.textContent).not.toContain('0')
  })

  it('a grid stretches its tracks and equalises rows so no cell is left blank', () => {
    render(<BoardGrid testId="g"><div /><div /></BoardGrid>)
    const grid = screen.getByTestId('g')
    expect(grid.className).toContain('auto-rows-fr')
    expect(grid.style.gridTemplateColumns).toContain('auto-fit')
  })

  it('a filling grid wraps and lets every card grow, so a short last row leaves no blank cell', () => {
    render(<BoardGrid testId="f" fill><div /><div /></BoardGrid>)
    const grid = screen.getByTestId('f')
    expect(grid.className).toContain('flex-wrap')
    expect(grid.className).toContain('[&>*]:grow')
  })
})

describe('small marks', () => {
  it('MetricPill shows a dash for an absent figure, never zero', () => {
    render(<MetricPill label="Cost" value={null} testId="p" />)
    expect(screen.getByTestId('p').textContent).toContain('—')
    expect(screen.getByTestId('p').textContent).not.toContain('0')
  })

  it('StatusMark carries its word as the accessible name', () => {
    render(<StatusMark tone="bad" label="Overdue" />)
    expect(screen.getByRole('img', { name: 'Overdue' })).toBeTruthy()
  })

  it('PlatformChips are chips, one per platform, and choosing one again clears it', () => {
    const onChange = vi.fn()
    render(<PlatformChips label="Platform" allLabel="All" platforms={['meta', 'tiktok', 'meta']} value="meta" onChange={onChange} />)
    expect(screen.queryByRole('combobox')).toBeNull()
    expect(screen.getAllByRole('button').length).toBe(3)
    fireEvent.click(screen.getByTestId('platform-chips-meta'))
    expect(onChange).toHaveBeenCalledWith('')
  })
})

describe('EmptyState next step', () => {
  it('offers the one step that fills the screen, as a link or as a button', () => {
    const onClick = vi.fn()
    const { rerender } = render(<MemoryRouter><EmptyState title="Nothing yet" next={{ label: 'Connect', to: '/integrations' }} /></MemoryRouter>)
    expect(screen.getByTestId('empty-next').getAttribute('href')).toBe('/integrations')
    rerender(<MemoryRouter><EmptyState title="Nothing yet" next={{ label: 'Add', onClick }} /></MemoryRouter>)
    fireEvent.click(screen.getByTestId('empty-next'))
    expect(onClick).toHaveBeenCalled()
  })
})

describe('Sheet', () => {
  it('splits a change into named steps: next, back, then done', () => {
    const done = vi.fn()
    render(<Sheet open onClose={() => undefined} title="Move" onDone={done} steps={[{ key: 'a', title: 'One', body: 'first' }, { key: 'b', title: 'Two', body: 'second' }]} />)
    expect(screen.getByText('first')).toBeTruthy()
    fireEvent.click(screen.getByTestId('sheet-next'))
    expect(screen.getByText('second')).toBeTruthy()
    fireEvent.click(screen.getByTestId('sheet-done'))
    expect(done).toHaveBeenCalledTimes(1)
    fireEvent.click(screen.getByTestId('sheet-back'))
    expect(screen.getByText('first')).toBeTruthy()
  })
})
