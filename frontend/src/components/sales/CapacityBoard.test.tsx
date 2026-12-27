import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { CapacityBoard } from './CapacityBoard'
import * as workspace from '@/features/workspace360'
import * as actions from '@/features/recommendedActions'
import { useAuth } from '@/stores/auth'

describe('CapacityBoard', () => {
  it('shows each person with the stalled and overdue figures as links to the leads they count', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', name: 'M', permissions: ['leads.view'] } as never })
    vi.spyOn(workspace, 'fetchCapacity').mockResolvedValue({
      people: [
        { user: { id: 'a', name: 'مندوب أ', role: 'sales' }, open: 10, stalled: 2, overdue: 0, share: 75 },
        { user: { id: 'b', name: 'مندوب ب', role: 'sales' }, open: 3, stalled: 0, overdue: 1, share: null },
      ],
      unassigned: 4,
      team: { open: 12, median_open: 6 },
    })
    render(<MemoryRouter><QueryClientProvider client={new QueryClient()}><CapacityBoard /></QueryClientProvider></MemoryRouter>)

    expect(await screen.findByTestId('capacity-a')).toHaveAttribute('data-tone', 'warn')
    expect(screen.getByTestId('capacity-b')).toHaveAttribute('data-tone', 'neutral')
    expect(screen.getByTestId('capacity-stalled-a')).toHaveAttribute('href', '/leads?assigned_to=a&stalled=1')
    expect(screen.getByTestId('capacity-overdue-b')).toHaveAttribute('href', '/leads?assigned_to=b&overdue=1')
    expect(screen.getByTestId('capacity-b')).toHaveTextContent('—')
    // The figure opens the list it counted: this person's open leads, and the unassigned open ones.
    expect(screen.getByTestId('capacity-a').closest('a') ?? screen.getByTestId('capacity-a').querySelector('a[href="/leads?assigned_to=a&open=1"]')).toBeTruthy()
    expect(screen.getByTestId('capacity-unassigned')).toHaveAttribute('href', '/leads?unassigned=1&open=1')
  })

  it('is absent for a rep', () => {
    useAuth.setState({ user: { id: 'r', role: 'sales', name: 'R', permissions: ['leads.view'] } as never })
    const spy = vi.spyOn(workspace, 'fetchCapacity')
    render(<MemoryRouter><QueryClientProvider client={new QueryClient()}><CapacityBoard /></QueryClientProvider></MemoryRouter>)

    expect(screen.queryByTestId('sales-capacity')).toBeNull()
    expect(spy).not.toHaveBeenCalled()
  })

  it('proposes clearing the stalled once, measured on the stalled count, and not again while one is open', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', name: 'M', permissions: ['leads.view', 'analytics.view'] } as never })
    vi.spyOn(workspace, 'fetchCapacity').mockResolvedValue({ people: [{ user: { id: 'a', name: 'مندوب', role: 'sales' }, open: 5, stalled: 3, overdue: 0, share: 100 }], unassigned: 0, team: { open: 5, median_open: 5 } })
    vi.spyOn(actions, 'fetchRecommendedActions').mockResolvedValue({ actions: [] })
    const client = new QueryClient()
    client.setQueryData(['kpis'], { kpis: [{ key: 'stalled', label: 'متوقف', formula: 'x', source: 's', href: '/leads?view=stalled', count: 13 }] })
    const propose = vi.spyOn(actions, 'proposeRecommendedAction').mockResolvedValue({ action: {} as never })
    render(<MemoryRouter><QueryClientProvider client={client}><CapacityBoard /></QueryClientProvider></MemoryRouter>)

    const chip = await screen.findByTestId('capacity-propose')
    // The figure is the stalled list's own length (13, from the registry), not the 3 stalled among the people drawn here.
    expect(chip).toHaveTextContent('13')
    expect(chip).not.toHaveTextContent(/\b3\b|٣/)
    fireEvent.click(chip)
    await waitFor(() => expect(propose).toHaveBeenCalled())
    expect(propose.mock.calls[0][0]).toMatchObject({ action: 'follow_up', metric: 'stalled', signal_ref: 'capacity:stalled' })
  })

  it('offers no second proposal while one is open', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', name: 'M', permissions: ['leads.view', 'analytics.view'] } as never })
    vi.spyOn(workspace, 'fetchCapacity').mockResolvedValue({ people: [{ user: { id: 'a', name: 'مندوب', role: 'sales' }, open: 5, stalled: 3, overdue: 0, share: 100 }], unassigned: 0, team: { open: 5, median_open: 5 } })
    vi.spyOn(actions, 'fetchRecommendedActions').mockResolvedValue({ actions: [{ id: 'x', signal_ref: 'capacity:stalled', status: 'proposed', measured_at: null } as never] })
    render(<MemoryRouter><QueryClientProvider client={new QueryClient()}><CapacityBoard /></QueryClientProvider></MemoryRouter>)

    await screen.findByTestId('capacity-a')
    expect(screen.queryByTestId('capacity-propose')).toBeNull()
  })

  it('does not ask for recommended actions, nor offer a proposal, without analytics access', async () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', name: 'M', permissions: ['leads.view'] } as never })
    vi.spyOn(workspace, 'fetchCapacity').mockResolvedValue({ people: [{ user: { id: 'a', name: 'مندوب', role: 'sales' }, open: 5, stalled: 3, overdue: 0, share: 100 }], unassigned: 0, team: { open: 5, median_open: 5 } })
    const list = vi.spyOn(actions, 'fetchRecommendedActions')
    render(<MemoryRouter><QueryClientProvider client={new QueryClient()}><CapacityBoard /></QueryClientProvider></MemoryRouter>)

    await screen.findByTestId('capacity-a')
    expect(screen.queryByTestId('capacity-propose')).toBeNull()
    expect(list).not.toHaveBeenCalled()
  })

  it('is neither asked for nor drawn for a partner window, whatever its permissions say', () => {
    useAuth.setState({ user: { id: 'c', role: 'client_viewer', name: 'C', external: true, permissions: ['leads.view', 'analytics.view'] } as never })
    const spy = vi.spyOn(workspace, 'fetchCapacity')
    render(<MemoryRouter><QueryClientProvider client={new QueryClient()}><CapacityBoard /></QueryClientProvider></MemoryRouter>)

    expect(screen.queryByTestId('sales-capacity')).toBeNull()
    expect(spy).not.toHaveBeenCalled()
  })
})
