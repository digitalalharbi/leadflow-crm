import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { VisitConflictNotice } from './VisitConflictNotice'
import { visitConflictsOf } from '@/features/visits'
import { ApiError } from '@/lib/api'
import { useAuth } from '@/stores/auth'

const conflicts = [
  { kind: 'rep' as const, appointment_id: 'a1', at: '2027-01-05T09:00:00Z' },
  { kind: 'unit' as const, appointment_id: 'a2', at: '2027-01-05T09:30:00Z' },
]

describe('a booking that collides', () => {
  it('names each kind of collision once and offers the override only to someone who sees the whole floor', () => {
    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: undefined } as never })
    const override = vi.fn()
    render(<VisitConflictNotice conflicts={[...conflicts, conflicts[0]]} onOverride={override} />)

    expect(screen.getAllByTestId(/^visit-conflict-(rep|unit|capacity)$/)).toHaveLength(2)
    fireEvent.click(screen.getByTestId('visit-conflict-override'))
    expect(override).toHaveBeenCalledTimes(1)
  })

  it('gives a rep no override button', () => {
    useAuth.setState({ user: { id: 'u', role: 'sales', permissions: undefined } as never })
    render(<VisitConflictNotice conflicts={conflicts} onOverride={() => {}} />)

    expect(screen.queryByTestId('visit-conflict-override')).toBeNull()
  })

  it('reads the collisions only from a 409 that carries them', () => {
    expect(visitConflictsOf(new ApiError('visit_conflict', 409, { conflicts } as never))).toHaveLength(2)
    expect(visitConflictsOf(new ApiError('visit_conflict', 422, { conflicts } as never))).toBeNull()
    expect(visitConflictsOf(new ApiError('x', 409, null))).toBeNull()
    expect(visitConflictsOf(new Error('x'))).toBeNull()
  })
})
