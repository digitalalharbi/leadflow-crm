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

  it('flags leads left on a stopped account with a way to reassign them, and an active person with none', () => {
    const rows: TeamMember[] = [
      { ...base, id: 'a', name: 'موقوف', email: 'a@example.test', active: false, leads: 7 },
      { ...base, id: 'b', name: 'فاضي', email: 'b@example.test', leads: 0 },
      { ...base, id: 'c', name: 'قديم', email: 'c@example.test', leads: null, qualified: null, won: null },
    ]
    renderWithProviders(<TeamBoard members={rows} language="ar" />)
    expect(screen.getByTestId('team-card-a')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('team-reassign-a')).toHaveAttribute('href', '/leads?assigned_to=a')
    expect(screen.getByTestId('team-card-b')).toHaveAttribute('data-tone', 'warn')
    expect(screen.getByTestId('team-card-c')).toHaveAttribute('data-tone', 'good')
    expect(screen.getByTestId('team-card-c')).toHaveTextContent('—')
    fireEvent.click(screen.getByTestId('team-status-orphaned'))
    expect(screen.queryByTestId('team-card-b')).toBeNull()
    expect(screen.getByTestId('team-card-a')).toBeInTheDocument()
  })

  it('reads the team total as a dash when nobody has a measured figure', () => {
    renderWithProviders(<TeamBoard members={[{ ...base, id: 'x', name: 'عضو', email: 'x@example.test', leads: null, qualified: null, won: null }]} language="ar" />)
    expect(screen.getByTestId('metric-team-total-leads')).toHaveTextContent('—')
    expect(screen.getByTestId('metric-team-win-rate')).toHaveTextContent('—')
  })
})
