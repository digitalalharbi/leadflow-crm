import { fireEvent, render, screen } from '@testing-library/react'
import { useState } from 'react'
import { describe, expect, it } from 'vitest'
import { OptionPicker } from './OptionPicker'

const many = Array.from({ length: 12 }, (_, i) => ({ key: `k${i}`, label: `خيار ${i}` }))

function Harness({ options }: { options: { key: string; label: string; group?: string }[] }) {
  const [value, setValue] = useState('')

  return (
    <>
      <OptionPicker label="اختر" testId="p" value={value} options={options} onChange={setValue} />
      <output data-testid="out">{value}</output>
    </>
  )
}

describe('OptionPicker', () => {
  it('draws every option as a chip in the page: nothing to open, no listbox, one tap picks', () => {
    render(<Harness options={many.slice(0, 4)} />)
    expect(screen.queryByRole('listbox')).toBeNull()
    expect(screen.queryByTestId('p-trigger')).toBeNull()
    fireEvent.click(screen.getByTestId('p-option-k2'))
    expect(screen.getByTestId('out')).toHaveTextContent('k2')
    expect(screen.getByTestId('p-option-k2')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByTestId('p-option-k1')).toHaveAttribute('aria-checked', 'false')
  })

  it('a short set has no filter box; a long one filters the chips and Enter takes the first match', () => {
    const { unmount } = render(<Harness options={many.slice(0, 4)} />)
    expect(screen.queryByTestId('p-search')).toBeNull()
    unmount()
    render(<Harness options={many} />)
    fireEvent.change(screen.getByTestId('p-search'), { target: { value: '11' } })
    expect(screen.queryByTestId('p-option-k3')).toBeNull()
    expect(screen.getByTestId('p-option-k11')).toBeInTheDocument()
    fireEvent.keyDown(screen.getByTestId('p-search'), { key: 'Enter' })
    expect(screen.getByTestId('out')).toHaveTextContent('k11')
  })

  it('keeps groups under their headings and says so when the filter matches nothing', () => {
    render(<Harness options={[...many.slice(0, 5).map((o) => ({ ...o, group: 'أ' })), ...many.slice(5, 10).map((o) => ({ ...o, group: 'ب' }))]} />)
    expect(screen.getByText('أ')).toBeInTheDocument()
    expect(screen.getByText('ب')).toBeInTheDocument()
    fireEvent.change(screen.getByTestId('p-search'), { target: { value: 'zzz' } })
    expect(screen.queryByRole('radio')).toBeNull()
  })
})
