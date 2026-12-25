import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LeadNotesBoard } from './LeadNotesBoard'
import type { FollowUp, LeadNote } from '@/types/api'

const note: LeadNote = { id: 'n1', body: 'طلب عرض سعر', user: null, created_at: new Date().toISOString() }
const followUp = { id: 'f1', due_at: new Date(Date.now() + 3_600_000).toISOString(), note: 'اتصال مساءً', status: 'pending', is_overdue: false } as FollowUp

describe('notes and follow-ups board', () => {
  it('opens on notes, switches to follow-ups with a card, and adds a note from the card', async () => {
    const add = vi.fn()
    render(<LeadNotesBoard notes={[note]} followUps={[followUp]} nextFollowUpAt={followUp.due_at} overdue={false} onAddNote={add} />)

    expect(screen.getByTestId('notes-list').textContent).toContain('طلب عرض سعر')
    await userEvent.click(screen.getByTestId('nb-add-note'))
    expect(add).toHaveBeenCalled()

    await userEvent.click(screen.getByTestId('nb-card-followups').querySelector('button')!)
    expect(screen.getByTestId('nb-panel-followups').textContent).toContain('اتصال مساءً')
    expect(screen.queryByTestId('notes-list')).toBeNull()
  })

  it('shows a dash, not a date, when there is no next follow-up', () => {
    render(<LeadNotesBoard notes={[]} followUps={[]} nextFollowUpAt={null} overdue={false} onAddNote={() => {}} />)
    expect(screen.getByTestId('nb-card-followups').querySelector('[data-part="what"]')?.textContent).toBe('—')
  })
})
