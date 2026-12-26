import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { Hint } from './Hint'

describe('Hint', () => {
  it('is an icon button carrying the sentence, never a line of text on the page', () => {
    render(<Hint text="شرح قصير" />)
    expect(screen.getByRole('button', { name: 'شرح قصير' })).toHaveAttribute('title', 'شرح قصير')
    expect(screen.getByRole('tooltip')).toHaveTextContent('شرح قصير')
  })

  it('opens on a tap, because a phone does not focus a button on press, and closes on a second tap', () => {
    render(<Hint text="شرح" />)
    const mark = screen.getByRole('button', { name: 'شرح' })
    expect(mark).toHaveAttribute('aria-expanded', 'false')
    expect(screen.getByRole('tooltip')).toHaveClass('hidden')
    fireEvent.click(mark)
    expect(mark).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByRole('tooltip')).toHaveClass('block')
    fireEvent.click(mark)
    expect(mark).toHaveAttribute('aria-expanded', 'false')
  })
})
