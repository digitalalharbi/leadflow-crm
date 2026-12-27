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
    expect(container.querySelector('[data-tone]')?.getAttribute('data-tone')).toBe('bad')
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

  it('takes a mark, a subtitle, a badge and a selected ring, and is a list item on request', () => {
    const { container } = render(<ul><BoardCard as="li" title="Org" subtitle="org.example" mark={<i data-testid="m" />} badge={<b data-testid="b" />} active what="a" decision="b" testId="c" /></ul>)
    expect(screen.getByTestId('c').tagName).toBe('LI')
    expect(screen.getByTestId('c').className).toContain('ring-[var(--brand)]')
    expect(screen.getByTestId('m')).toBeTruthy()
    expect(screen.getByTestId('b')).toBeTruthy()
    expect(container.textContent).toContain('org.example')
  })

  it('makes the name a button that opens the thing when asked', () => {
    let opened = 0
    render(<BoardCard title="Open me" onOpen={() => { opened += 1 }} what="a" decision="b" />)
    screen.getByRole('button', { name: 'Open me' }).click()
    expect(opened).toBe(1)
  })
  it('a long what text with a figure wraps the figure, never squeezes the text to a sliver', () => {
    const long = 'نص طويل جدًا يصف ما حدث في هذه البطاقة ويحتاج أن يلتف على عدة أسطر دون أن ينضغط'
    render(<BoardCard title="t" what={long} whatValue="1,100 / 1,000" decision="b" whatTestId="w" />)
    const box = screen.getByTestId('w')
    expect(box.className).toContain('flex-wrap')
    const text = Array.from(box.querySelectorAll('span')).find((el) => el.textContent === long) as HTMLElement
    expect(text.className).toContain('min-w-[4.5rem]')
    expect(text.className).toContain('basis-0')
    expect(box.textContent).toContain('1,100 / 1,000')
  })
})
