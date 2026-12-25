import { useState } from 'react'
import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { FormSelect } from './FormSelect'

const options = [{ key: 'a', label: 'فيلا' }, { key: 'b', label: 'شقة' }, { key: 'c', label: 'أرض' }]

function Field({ onFocus, disabled }: { onFocus?: () => void; disabled?: boolean }) {
  const [value, setValue] = useState('')
  return (
    <>
      <span id="l">نوع العقار</span><span id="e">اختر نوعًا</span>
      <FormSelect testId="p" value={value} options={options} onChange={setValue} labelledBy="l" describedBy="e" invalid required disabled={disabled} onFocus={onFocus} />
    </>
  )
}

describe('a choice on a public form', () => {
  it('is announced by its label and its error, and says when it was first touched', async () => {
    const onFocus = vi.fn()
    render(<Field onFocus={onFocus} />)
    const group = screen.getByRole('radiogroup', { name: 'نوع العقار' })
    expect(group).toHaveAccessibleDescription('اختر نوعًا')
    expect(group).toHaveAttribute('aria-invalid', 'true')
    expect(group).toHaveAttribute('aria-required', 'true')
    await userEvent.click(screen.getByTestId('p-option-b'))
    expect(onFocus).toHaveBeenCalled()
  })

  it('is one Tab stop, and the arrows move the choice', async () => {
    render(<Field />)
    await userEvent.tab()
    expect(screen.getByTestId('p-option-a')).toHaveFocus()
    await userEvent.keyboard('{ArrowDown}')
    expect(screen.getByTestId('p-option-b')).toHaveFocus()
    expect(screen.getByTestId('p-option-b')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getAllByRole('radio').filter((r) => r.tabIndex === 0)).toHaveLength(1)
  })

  it('cannot be answered while it is disabled', async () => {
    render(<Field disabled />)
    await userEvent.click(screen.getByTestId('p-option-b'))
    expect(screen.getByTestId('p-option-b')).toHaveAttribute('aria-checked', 'false')
  })
})
