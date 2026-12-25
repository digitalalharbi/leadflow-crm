import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it } from 'vitest'
import { Fold } from './Fold'

describe('Fold', () => {
  it('mounts its body only when opened and reports its state', async () => {
    render(<Fold title="الفواتير" summary={2} testId="f"><p>body</p></Fold>)
    expect(screen.queryByText('body')).toBeNull()
    expect(screen.getByTestId('f-toggle')).toHaveAttribute('aria-expanded', 'false')
    await userEvent.click(screen.getByTestId('f-toggle'))
    expect(screen.getByText('body')).toBeInTheDocument()
    expect(screen.getByTestId('f-toggle')).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByText('2')).toBeInTheDocument()
  })
})
