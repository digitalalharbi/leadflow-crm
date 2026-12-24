import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { BoardCard, BoardGrid } from './BoardCard'

describe('BoardCard', () => {
  it('turns its arrow with the page direction and keeps what/decision in separate boxes', () => {
    const { container, rerender } = render(<BoardCard title="t" what="a" decision="b" rtl />)
    expect(container.querySelectorAll('[data-part]').length).toBe(2)
    const rtlArrow = container.querySelector('svg.lucide-arrow-left')
    expect(rtlArrow).not.toBeNull()
    rerender(<BoardCard title="t" what="a" decision="b" rtl={false} />)
    expect(container.querySelector('svg.lucide-arrow-right')).not.toBeNull()
  })

  it('paints the decision box in the state tone and floors a non-zero share so it stays visible', () => {
    const { container } = render(<BoardCard title="t" tone="bad" share={0.4} what="a" decision="b" />)
    expect(container.querySelector('article')?.getAttribute('data-tone')).toBe('bad')
    expect((container.querySelector('[style*="width"]') as HTMLElement).style.width).toBe('4%')
  })

  it('renders nothing for a figure that was not given, and shows a given zero', () => {
    const { rerender } = render(<BoardCard title="t" what="a" decision="b" testId="c" />)
    expect(screen.getByTestId('c').querySelector('header span.tabular-nums')).toBeNull()
    rerender(<BoardCard title="t" figure={0} what="a" decision="b" testId="c" />)
    expect(screen.getByTestId('c').querySelector('header span.tabular-nums')?.textContent).toBe('0')
  })

  it('a grid with one card still fills the row', () => {
    render(<BoardGrid testId="g"><BoardCard title="t" what="a" decision="b" /></BoardGrid>)
    expect(screen.getByTestId('g').style.gridTemplateColumns).toContain('1fr')
  })
})
