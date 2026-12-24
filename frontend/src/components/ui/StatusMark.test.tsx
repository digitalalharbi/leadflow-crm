import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { AlertTriangle } from 'lucide-react'
import { StatusMark } from './StatusMark'
import { MetricPill } from './MetricPill'

describe('StatusMark', () => {
  it('is a dot without an icon and a disc with one, both named by the word', () => {
    const { rerender } = render(<StatusMark label="Live" tone="good" />)
    expect(screen.getByRole('img', { name: 'Live' }).className).toContain('size-2.5')
    rerender(<StatusMark label="Down" tone="bad" icon={AlertTriangle} />)
    const disc = screen.getByRole('img', { name: 'Down' })
    expect(disc.className).toContain('size-5')
    expect(disc.getAttribute('title')).toBe('Down')
  })
})

describe('MetricPill', () => {
  it('clips a long label with the name on hover and keeps the figure whole', () => {
    render(<MetricPill label="A very long metric name that must not widen the row" value="1,240" testId="p" />)
    const pill = screen.getByTestId('p')
    expect(pill.getAttribute('title')).toContain('very long')
    expect(pill.querySelector('span')?.className).toContain('truncate')
    expect(pill.querySelector('b')?.className).toContain('shrink-0')
  })

  it('shows a dash for an empty string too', () => {
    render(<MetricPill label="x" value="" testId="p" />)
    expect(screen.getByTestId('p').textContent).toContain('—')
  })
})
