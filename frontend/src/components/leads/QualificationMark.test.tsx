import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QualificationMark } from './QualificationMark'

describe('QualificationMark', () => {
  it('shows unreachable, and nothing for a lead nobody has judged', () => {
    const { rerender } = render(<QualificationMark status="unreachable" />)
    expect(screen.getByTestId('qualification-mark')).toHaveAttribute('data-status', 'unreachable')

    rerender(<QualificationMark status="unqualified" />)
    expect(screen.queryByTestId('qualification-mark')).toBeNull()
  })
})
