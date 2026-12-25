import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Link, MemoryRouter, Outlet, Route, Routes } from 'react-router-dom'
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

  it('keeps the menu alive when a page throws, and the next page is not trapped by it', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    broken = true
    const Shell = () => (
      <div>
        <nav><Link to="/broken" data-testid="go-broken">x</Link><Link to="/fine" data-testid="go-fine">y</Link></nav>
        <RenderBoundary><Outlet /></RenderBoundary>
      </div>
    )
    render(
      <MemoryRouter initialEntries={['/broken']}>
        <Routes><Route element={<Shell />}><Route path="/broken" element={<Page />} /><Route path="/fine" element={<p data-testid="fine">fine</p>} /></Route></Routes>
      </MemoryRouter>,
    )
    expect(screen.getByTestId('render-failed')).toBeTruthy()
    expect(screen.getByTestId('go-fine')).toBeTruthy()
    await userEvent.click(screen.getByTestId('go-fine'))
    expect(screen.getByTestId('fine')).toBeTruthy()
    expect(screen.queryByTestId('render-failed')).toBeNull()
  })
})
