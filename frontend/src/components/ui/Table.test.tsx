import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { Table, Td, Tr } from './Table'

describe('Td', () => {
  it('clips a long plain-text cell and keeps the full text on hover', () => {
    const name = 'اسم حملة طويل جدا جدا يتجاوز الحد المعتاد للخلية في الجدول'
    render(<Table><tbody><Tr><Td>{name}</Td><Td>قصير</Td></Tr></tbody></Table>)
    const long = screen.getByText(name)
    expect(long).toHaveAttribute('title', name)
    expect(long.className).toContain('truncate')
    expect(screen.getByText('قصير')).not.toHaveAttribute('title')
  })

  it('leaves an explicit title and rich content alone', () => {
    render(<Table><tbody><Tr><Td title="x">{'a'.repeat(60)}</Td><Td data-testid="rich"><b>{'b'.repeat(60)}</b></Td></Tr></tbody></Table>)
    expect(screen.getByTitle('x')).toBeInTheDocument()
    expect(screen.getByTestId('rich')).not.toHaveAttribute('title')
  })
})
