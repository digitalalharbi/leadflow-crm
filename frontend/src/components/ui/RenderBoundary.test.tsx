import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { RenderBoundary } from './RenderBoundary'

let broken = true
function Page() {
  if (broken) throw new TypeError("Cannot read properties of undefined (reading 'find')")
  return <p data-testid="page">ok</p>
}

describe('RenderBoundary', () => {
  it('shows the designed error state instead of a white screen, and retry draws the page again', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    render(<MemoryRouter><RenderBoundary><Page /></RenderBoundary></MemoryRouter>)
    expect(screen.getByTestId('render-failed')).toBeTruthy()
    broken = false
    await userEvent.click(screen.getByRole('button'))
    expect(screen.getByTestId('page')).toBeTruthy()
  })
})
