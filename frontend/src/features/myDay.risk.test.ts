import { describe, expect, it } from 'vitest'
import { rankRisk, type DayItem } from './myDay'

const now = Date.parse('2026-12-25T12:00:00Z')
const row = (over: Partial<DayItem>): DayItem => ({
  id: 'x', name: 'عميل', phone: null, whatsapp: null, city: null, status: 'contacted', temperature: null, kind: 'overdue', kinds: ['overdue'],
  sla: null, waiting_since: null, due_at: null, follow_up_id: null, appointment_at: null, ...over,
})
const ago = (days: number) => new Date(now - days * 86_400_000).toISOString()

describe('rankRisk', () => {
  it('puts a missed first contact first, then the oldest promise, a hot lead ahead of an equal one', () => {
    const ranked = rankRisk([
      row({ id: 'old', due_at: ago(10) }),
      row({ id: 'hot', due_at: ago(10), temperature: 'hot' }),
      row({ id: 'sla', kind: 'first_contact', kinds: ['first_contact', 'sla_breached'] }),
      row({ id: 'new', due_at: ago(1) }),
    ], now)
    expect(ranked.map((r) => r.item.id)).toEqual(['sla', 'hot', 'old'])
  })

  it('never ranks a customer the late list does not hold', () => {
    expect(rankRisk([row({ id: 'a', kind: 'today', kinds: ['today'] }), row({ id: 'b', kind: 'appointment', kinds: ['appointment'] })], now)).toEqual([])
  })

  it('ranks legacy rows with no temperature, no due time and no name without throwing', () => {
    const ranked = rankRisk([row({ id: 'l1', name: '', temperature: null, due_at: null }), row({ id: 'l2', due_at: 'not a date' })], now)
    expect(ranked).toHaveLength(2)
    expect(ranked.every((r) => Number.isFinite(r.score))).toBe(true)
  })

  it('caps a very old promise so one forgotten row does not bury a hot lead', () => {
    const ranked = rankRisk([row({ id: 'ancient', due_at: ago(900) }), row({ id: 'hot', due_at: ago(25), temperature: 'hot' })], now)
    expect(ranked[0].item.id).toBe('hot')
  })
})
