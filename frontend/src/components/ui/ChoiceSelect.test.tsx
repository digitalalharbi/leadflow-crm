import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'
import { describe, expect, it } from 'vitest'
import { ChoiceSelect } from './ChoiceSelect'

function Harness({ options, initial = '' }: { options: string[]; initial?: string }) {
  const [value, setValue] = useState(initial)
  return (
    <>
      <ChoiceSelect label="النوع" value={value} onChange={(e) => setValue(e.target.value)} data-testid="kind">
        <option value="" disabled>اختر</option>
        {options.map((o) => <option key={o} value={o}>{`خيار ${o}`}</option>)}
      </ChoiceSelect>
      <output data-testid="out">{value}</output>
    </>
  )
}

describe('ChoiceSelect', () => {
  it('shows a few short options as chips and reports the key', async () => {
    const user = userEvent.setup()
    render(<Harness options={['a', 'b', 'c']} initial="a" />)
    expect(screen.queryByRole('combobox')).toBeNull()
    expect(screen.getByTestId('kind-a')).toHaveAttribute('aria-checked', 'true')
    await user.click(screen.getByTestId('kind-c'))
    expect(screen.getByTestId('out')).toHaveTextContent('c')
    expect(screen.getByTestId('kind-c')).toHaveAttribute('aria-checked', 'true')
  })

  it('drops the disabled placeholder so it is never a choice', () => {
    render(<Harness options={['a', 'b']} />)
    expect(screen.queryByText('اختر')).toBeNull()
  })

  it('turns a long list into an open picker of chips with a filter, nothing opens', async () => {
    const user = userEvent.setup()
    render(<Harness options={['a', 'b', 'c', 'd', 'e', 'f', 'g']} />)
    await user.click(screen.getByTestId('kind-option-f'))
    expect(screen.getByTestId('out')).toHaveTextContent('f')
  })

  it('inline keeps every choice as a chip however many there are, and reports the key', async () => {
    const user = userEvent.setup()
    function Inline() {
      const [value, setValue] = useState('')
      return (
        <>
          <ChoiceSelect inline label="المشروع" value={value} onChange={(e) => setValue(e.target.value)} data-testid="proj">
            <option value="">الكل</option>
            {['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'].map((o) => <option key={o} value={o}>{`مشروع طويل الاسم جدًا ${o}`}</option>)}
          </ChoiceSelect>
          <output data-testid="out">{value}</output>
        </>
      )
    }
    render(<Inline />)
    expect(screen.getAllByRole('radio').length).toBe(9)
    expect(screen.queryByTestId('proj-option-f')).toBeNull()
    await user.click(screen.getByTestId('proj-f'))
    expect(screen.getByTestId('out')).toHaveTextContent('f')
    expect(screen.getByTestId('proj-f')).toHaveAttribute('aria-checked', 'true')
  })
})
