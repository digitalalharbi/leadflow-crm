import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { Hint } from './Hint'

describe('Hint', () => {
  it('is an icon button carrying the sentence, never a line of text on the page', () => {
    render(<Hint text="شرح قصير" />)
    expect(screen.getByRole('button', { name: 'شرح قصير' })).toHaveAttribute('title', 'شرح قصير')
    expect(screen.getByRole('tooltip')).toHaveTextContent('شرح قصير')
  })
})
