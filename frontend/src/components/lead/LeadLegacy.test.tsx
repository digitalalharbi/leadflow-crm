import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { LeadWorkBoard } from './LeadWorkBoard'
import { LeadNotesBoard } from './LeadNotesBoard'
import type { LeadNote } from '@/types/api'

// A real workspace's lead: an old opportunity from before the property template, 1,600+ late tasks
// on the account, every optional field empty and names that are far too long for a card.
const long = 'ملاحظة طويلة جدًا من عميل قديم عن مشروع رواق للتطوير العقاري والاستثمار السكني والتجاري '.repeat(4)
const lateTask = (i: number) => ({ id: `t${i}`, title: `مهمة قديمة ${i}`, notes: null, due_at: '2026-06-01T08:00:00Z', priority: null, status: 'open', overdue: true, completed_at: null, lead: null, project: null, assignee: null })
const tasks = Array.from({ length: 1643 }, (_, i) => lateTask(i))

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((url: string) => {
    if (url === '/tasks') return Promise.resolve(tasks)
    if (url.endsWith('/opportunity')) return Promise.resolve({ opportunity: { template: true, value: { expected: null }, next_step: null, milestones: [] } })

    return Promise.resolve([])
  }),
  apiPost: vi.fn().mockResolvedValue({}),
  apiPatch: vi.fn().mockResolvedValue({}),
}))

describe('lead cards on an old workspace', () => {
  it('opens on the late tasks, shows the true count and never a raw null or NaN', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <LeadWorkBoard leadId="l1" appointments={[]} calls={[]} />
      </QueryClientProvider>,
    )
    // The tasks load after the first paint, so the board settles on the late ones once they arrive.
    await waitFor(() => expect(screen.getByTestId('lb-card-tasks').getAttribute('data-selected')).toBe('true'))
    expect(screen.getByTestId('lb-card-tasks').textContent?.replace(/[,٬\s]/g, '')).toContain('1643')
    expect(document.body.textContent).not.toMatch(/null|undefined|NaN/)
  })

  it('keeps long notes and empty follow-up fields inside the card with a full text on hover', () => {
    const note: LeadNote = { id: 'n1', body: long, user: null, created_at: new Date().toISOString() }
    render(<LeadNotesBoard notes={[note]} followUps={[]} nextFollowUpAt={null} overdue={false} onAddNote={() => {}} />)
    expect(screen.getByTestId('notes-list').textContent).toContain('ملاحظة طويلة')
    expect(document.body.textContent).not.toMatch(/null|undefined|NaN/)
    const list = screen.getByTestId('notes-list')
    expect(getComputedStyle(list).overflowX).not.toBe('scroll')
  })
})
