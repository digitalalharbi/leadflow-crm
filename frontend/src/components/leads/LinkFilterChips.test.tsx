import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { LinkFilterChips } from './LinkFilterChips'

describe('LinkFilterChips', () => {
  it('shows nothing when no link filtered the list', () => {
    const { container } = render(<LinkFilterChips filters={{ page: 1 }} onChange={() => {}} />)
    expect(container).toBeEmptyDOMElement()
  })

  it('shows one chip per link filter and removes only that one', () => {
    const onChange = vi.fn()
    render(<LinkFilterChips filters={{ funnel: 'opportunity', hier: { source: 'meta', campaign: 'C1' }, stalled: true }} onChange={onChange} />)
    expect(screen.getAllByTestId('link-filter-chip')).toHaveLength(4)
    fireEvent.click(screen.getAllByRole('button')[1])
    expect(onChange).toHaveBeenCalledWith({ hier: { campaign: 'C1' }, page: 1 })
  })
})
