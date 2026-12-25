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

describe('Sheet, followed from outside', () => {
  it('shows the step it is told to, reports a jump, and keeps an always-there action', () => {
    const jumped: number[] = []
    render(
      <Sheet open onClose={() => {}} title="t" wide hideDone dots={false} index={1} onIndexChange={(i) => jumped.push(i)} onDone={() => {}}
        footerExtra={<button type="button" data-testid="extra-save">save</button>}
        steps={[{ key: 'a', title: 'A', body: <p>first</p> }, { key: 'b', title: 'B', body: <p>second</p> }]} />,
    )
    expect(screen.getByText('second')).toBeInTheDocument()
    expect(screen.queryByText('first')).not.toBeInTheDocument()
    expect(screen.getByTestId('extra-save')).toBeInTheDocument()
    expect(screen.queryByTestId('sheet-done')).not.toBeInTheDocument()
    fireEvent.click(screen.getByTestId('sheet-back'))
    expect(jumped).toEqual([0])
  })
})
