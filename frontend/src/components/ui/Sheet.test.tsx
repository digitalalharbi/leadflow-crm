import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { Sheet } from './Sheet'

describe('Sheet', () => {
  it('draws nothing while closed and starts at the first step each time it opens', () => {
    const steps = [{ key: 'a', title: 'One', body: 'first' }, { key: 'b', title: 'Two', body: 'second' }]
    const { rerender } = render(<Sheet open={false} onClose={() => undefined} title="T" steps={steps} onDone={() => undefined} />)
    expect(screen.queryByTestId('sheet')).toBeNull()
    rerender(<Sheet open onClose={() => undefined} title="T" steps={steps} onDone={() => undefined} />)
    fireEvent.click(screen.getByTestId('sheet-next'))
    rerender(<Sheet open={false} onClose={() => undefined} title="T" steps={steps} onDone={() => undefined} />)
    rerender(<Sheet open onClose={() => undefined} title="T" steps={steps} onDone={() => undefined} />)
    expect(screen.getByText('first')).toBeTruthy()
  })

  it('keeps "next" off until the step is complete and closes on Escape', () => {
    const onClose = vi.fn()
    render(<Sheet open onClose={onClose} title="T" canAdvance={false} steps={[{ key: 'a', title: 'One', body: 'x' }, { key: 'b', title: 'Two', body: 'y' }]} onDone={() => undefined} />)
    expect((screen.getByTestId('sheet-next') as HTMLButtonElement).disabled).toBe(true)
    fireEvent.keyDown(document, { key: 'Escape' })
    expect(onClose).toHaveBeenCalled()
  })

  it('a single step is a plain sheet with the done button and no dots', () => {
    render(<Sheet open onClose={() => undefined} title="Only" steps={[{ key: 'a', title: 'x', body: 'body' }]} onDone={() => undefined} doneLabel="Save" />)
    expect(screen.getByTestId('sheet-done').textContent).toBe('Save')
    expect(screen.queryByTestId('sheet-next')).toBeNull()
    expect(screen.getByRole('dialog').getAttribute('aria-label')).toBe('Only')
  })
})
