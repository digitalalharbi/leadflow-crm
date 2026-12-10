import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { DateRangeBar } from './DateRangeBar'
import { presetRange } from '@/lib/dateRange'

describe('DateRangeBar', () => {
  it('a preset sets both ends and the matching one reads as pressed', () => {
    const onChange = vi.fn()
    const { rerender } = render(<DateRangeBar from="" to="" onChange={onChange} testId="r" />)

    expect(screen.getByTestId('r-all')).toHaveAttribute('aria-pressed', 'true')

    fireEvent.click(screen.getByTestId('r-month'))
    expect(onChange).toHaveBeenCalledWith(presetRange('month'))

    const month = presetRange('month')
    rerender(<DateRangeBar from={month.from} to={month.to} onChange={onChange} testId="r" />)
    expect(screen.getByTestId('r-month')).toHaveAttribute('aria-pressed', 'true')
    expect(screen.getByTestId('r-all')).toHaveAttribute('aria-pressed', 'false')
  })

  it('All clears both ends', () => {
    const onChange = vi.fn()
    render(<DateRangeBar from="2026-01-01" to="2026-01-31" onChange={onChange} testId="r" />)

    fireEvent.click(screen.getByTestId('r-all'))
    expect(onChange).toHaveBeenCalledWith({ from: '', to: '' })
  })
})
