import { fireEvent, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { TeamBoard, type TeamMember } from './TeamBoard'

const base: Omit<TeamMember, 'id' | 'name' | 'email'> = { roleKey: 'sales', roleLabel: 'مبيعات', active: true, isYou: false, leads: 10, qualified: 4, won: 2, lastSeen: null }
const members: TeamMember[] = [
  { ...base, id: '1', name: 'عضو أول', email: 'one@example.test', leads: 30 },
  { ...base, id: '2', name: 'عضو ثاني', email: 'two@example.test', roleKey: 'manager', roleLabel: 'مدير', active: false, leads: null, qualified: null, won: null },
]

describe('TeamBoard', () => {
  it('shows a dash, never zero, for a figure that was not measured', () => {
    renderWithProviders(<TeamBoard members={members} language="ar" />)
    expect(screen.getByTestId('team-card-2')).toHaveTextContent('—')
  })

  it('filters by role chip and by search', () => {
    renderWithProviders(<TeamBoard members={members} language="ar" />)
    fireEvent.click(screen.getByTestId('team-role-manager'))
    expect(screen.queryByTestId('team-card-1')).toBeNull()
    expect(screen.getByTestId('team-card-2')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('team-role-manager'))
    fireEvent.change(screen.getByTestId('team-search'), { target: { value: 'one@' } })
    expect(screen.queryByTestId('team-card-2')).toBeNull()
  })

  it('puts the busiest first', () => {
    renderWithProviders(<TeamBoard members={members} language="ar" />)
    expect(screen.getAllByTestId(/^team-card-/)[0]).toHaveAttribute('data-testid', 'team-card-1')
  })

  it('shows a pending invitation on the board and filters it with the invited chip', () => {
    const invitations = [{ id: 'i1', email: 'new@example.test', name: null, roleKey: 'sales', roleLabel: 'مبيعات', expired: false, note: 'ينتهي قريبًا' }]
    renderWithProviders(<TeamBoard members={members} invitations={invitations} language="ar" />)
    expect(screen.getByTestId('invitation-new@example.test')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('team-status-invited'))
    expect(screen.getByTestId('invitation-new@example.test')).toBeInTheDocument()
    expect(screen.queryByTestId('team-card-1')).toBeNull()
    fireEvent.click(screen.getByTestId('team-status-active'))
    expect(screen.queryByTestId('invitation-new@example.test')).toBeNull()
  })
})
