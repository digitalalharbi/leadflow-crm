import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { LeadWorkBoard } from './LeadWorkBoard'
import type { LeadAppointment, LeadCall } from '@/types/api'

const task = { id: 't1', title: 'اتصل بالعميل', notes: null, due_at: new Date(Date.now() - 3_600_000).toISOString(), priority: 'normal', status: 'open', overdue: true, completed_at: null, lead: null, project: null, assignee: null }

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((url: string) => {
    if (url === '/tasks') return Promise.resolve([task])
    if (url.endsWith('/opportunity')) return Promise.resolve({ opportunity: { template: false } })

    return Promise.resolve([])
  }),
  apiPost: vi.fn().mockResolvedValue({}),
  apiPatch: vi.fn().mockResolvedValue({}),
}))

const visit: LeadAppointment = { id: 'a1', scheduled_at: new Date(Date.now() + 86_400_000).toISOString(), duration_minutes: 30, status: 'confirmed', location: 'الموقع', notes: null, outcome_note: null, is_past: false }
const call: LeadCall = { id: 'c1', direction: 'outbound', status: 'no_answer', outcome: null, duration_seconds: null, by: null, at: new Date().toISOString() }

function mount(appointments: LeadAppointment[], calls: LeadCall[]) {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <LeadWorkBoard leadId="l1" appointments={appointments} calls={calls} onContact={() => {}} />
    </QueryClientProvider>,
  )
}

describe('the lead work board', () => {
  it('is one board of cards where each card opens its own panel, not stacked blocks', async () => {
    mount([visit], [call])
    // A late task is what needs the rep, so the board opens on it.
    expect(await screen.findByTestId('lb-panel-tasks')).toBeTruthy()
    expect(screen.getByTestId('lb-card-tasks').getAttribute('data-selected')).toBe('true')
    expect(screen.queryByTestId('appointments-panel')).toBeNull()

    await userEvent.click(screen.getByTestId('lb-card-appointments').querySelector('button')!)
    expect(screen.getByTestId('appointments-panel')).toBeTruthy()
    expect(screen.queryByTestId('lead-tasks')).toBeNull()

    await userEvent.click(screen.getByTestId('lb-card-communication').querySelector('button')!)
    expect(screen.getByTestId('calls-panel')).toBeTruthy()
  })

  it('leaves the opportunity card out for a project that does not use the template, and shows a dash for absent figures', async () => {
    mount([], [])
    await screen.findByTestId('lb-card-tasks')
    expect(screen.queryByTestId('lb-card-opportunity')).toBeNull()
    expect(screen.getByTestId('lb-card-appointments').querySelector('[data-part="what"]')?.textContent).not.toMatch(/\b0\b/)
  })
})
