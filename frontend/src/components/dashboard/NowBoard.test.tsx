import { screen, within } from '@testing-library/react'
import { beforeEach, describe, expect, it } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import type { DashboardData, User } from '@/types/api'
import { NowBoard, nowCards } from './NowBoard'

const lead = (id: string, name: string) => ({ id, full_name: name, project: { id: 'p', name: 'مشروع' } })

function payload(over: Partial<{ awaiting: number; overdue: number; today: number; hot: number; unassigned: number; rate: number | null; compare: boolean }> = {}): DashboardData {
  const o = { awaiting: 2, overdue: 3, today: 4, hot: 5, unassigned: 6, rate: 12.5, compare: true, ...over }

  return {
    summary: { total_leads: 40, qualified: 10, appointments: 4, won: 5, hot_leads: o.hot, unassigned: o.unassigned, conversion_rate: o.rate },
    today: { new_leads: 1, follow_ups_today: o.today, follow_ups_overdue: o.overdue, awaiting_first_contact: o.awaiting, first_contact_target_minutes: 30 },
    comparison: o.compare ? { from: '', to: '', total: 20, qualified: 5, hot: 1, appointments: 4, won: 0 } : null,
    hot_leads: [lead('1', 'سعد'), lead('2', 'نورة')],
    overdue_leads: [lead('3', 'فهد')],
    awaiting_contact_leads: [lead('4', 'ريم'), lead('5', 'خالد'), lead('6', 'منى'), lead('7', 'علي')],
  } as unknown as DashboardData
}

const asRole = (role: string) => useAuth.setState({ user: { id: 'u', role, permissions: ['leads.view', 'dashboard.view'] } as unknown as User })

describe('nowCards', () => {
  it('puts the cards that need a decision before the quiet ones, and keeps the rest in order', () => {
    const keys = nowCards(payload({ overdue: 0, today: 0, awaiting: 3, hot: 0, unassigned: 0 }), true).map((c) => c.key)
    expect(keys).toEqual(['sla', 'hot', 'tasks', 'unassigned', 'movement'])
    const quiet = nowCards(payload({ awaiting: 0, overdue: 2, hot: 0, today: 0, unassigned: 0 }), true).map((c) => c.key)
    expect(quiet.slice(0, 1)).toEqual(['tasks'])
  })

  it('counts only what is overdue on the tasks card, and goes to that list', () => {
    const tasks = nowCards(payload(), false).find((c) => c.key === 'tasks')!
    expect(tasks.count).toBe(3)
    expect(tasks.state).toBe('bad')
    expect(tasks.to).toBe('/follow-ups?bucket=overdue')
    expect(nowCards(payload({ overdue: 0 }), false).find((c) => c.key === 'tasks')!.to).toBe('/follow-ups?bucket=today')
  })

  it('shows the unassigned card to someone who sees every lead and to nobody else', () => {
    expect(nowCards(payload(), true).some((c) => c.key === 'unassigned')).toBe(true)
    expect(nowCards(payload(), false).some((c) => c.key === 'unassigned')).toBe(false)
  })

  it('keeps an unmeasured conversion as null, not zero', () => {
    expect(nowCards(payload({ rate: null }), false).find((c) => c.key === 'movement')!.count).toBeNull()
  })
})

describe('NowBoard', () => {
  beforeEach(() => asRole('manager'))

  it('draws each decision with its count, the first three leads and the way into the list', () => {
    renderWithProviders(<NowBoard data={payload()} />)
    expect(screen.getByTestId('now-sla-count')).toHaveTextContent('2')
    expect(within(screen.getByTestId('now-sla-leads')).getAllByRole('link')).toHaveLength(3)
    expect(screen.getByTestId('now-hot-go')).toHaveAttribute('href', '/leads?view=hot')
    expect(screen.getByTestId('now-unassigned-go')).toHaveAttribute('href', '/leads?unassigned=true')
  })

  it('shows dashes where nothing can be compared or measured', () => {
    renderWithProviders(<NowBoard data={payload({ rate: null, compare: false })} />)
    expect(screen.getByTestId('now-movement-count')).toHaveTextContent('—')
    for (const pill of within(screen.getByTestId('now-movement')).getAllByTestId('change-pill')) expect(pill).toHaveAttribute('data-kind', 'none')
  })

  it('hides the unassigned card from a rep', () => {
    asRole('sales')
    renderWithProviders(<NowBoard data={payload()} />)
    expect(screen.queryByTestId('now-unassigned')).toBeNull()
  })
})
