import { describe, expect, it } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { LeadBrief } from './LeadBrief'
import type { Lead, LeadAppointment } from '@/types/api'

const day = (n: number) => new Date(Date.now() + n * 86_400_000).toISOString()
const appt = (over: Partial<LeadAppointment>): LeadAppointment => ({ id: 'a', scheduled_at: day(-3), duration_minutes: 60, status: 'completed', location: null, notes: null, outcome_note: null, is_past: true, ...over })

/** A lead exactly as an old workspace holds it: almost everything empty. */
const legacy = { id: 'l', full_name: '', phone: null, status: 'new', temperature: 'cold', platform: null, campaign_name: null, created_at: day(-400), first_contact_at: null, last_contact_at: null, won_at: null, lost_at: null, deal_value: null, lost_reason: null, qualification_status: undefined, is_overdue: false, sla: null, re_engaged_count: undefined } as unknown as Lead

describe('lead brief', () => {
  it('reads an old lead with nothing filled in without a raw key, NaN or a crash', () => {
    render(<LeadBrief lead={legacy} appointments={[]} />)
    const card = screen.getByTestId('lead-brief')
    expect(card.textContent).not.toMatch(/leadBrief\.|NaN|undefined|null/)
    expect(within(card).getByTestId('brief-journey').querySelectorAll('li')).toHaveLength(6)
    expect(card.querySelector('[data-step="contact"]')?.getAttribute('data-state')).toBe('pending')
    expect(card.querySelector('[data-step="revenue"]')?.textContent).toContain('—')
  })

  it('explains why now from the record: a missed first contact, a broken promise, heat, the source and earlier visits', () => {
    const lead = { ...legacy, sla: { target_minutes: 15, elapsed_minutes: 95, breached: true }, is_overdue: true, temperature: 'hot', is_priority: true, platform: 'meta', campaign_name: 'حملة رواق', re_engaged_count: 2 } as Lead
    render(<LeadBrief lead={lead} appointments={[appt({}), appt({ id: 'b', status: 'cancelled' })]} />)
    const reasons = screen.getByTestId('brief-reasons').textContent ?? ''
    expect(reasons).toContain('حملة رواق')
    expect(screen.getByTestId('brief-reasons').querySelectorAll('[data-tone="bad"]').length).toBeGreaterThanOrEqual(3)
    expect(reasons).toMatch(/1/)
    expect(screen.getByTestId('lead-brief').querySelector('[data-step="contact"]')?.getAttribute('data-state')).toBe('late')
  })

  it('draws the whole path to revenue for a won customer and hides the amount from someone who may not see revenue', () => {
    const won = { ...legacy, status: 'won', won_at: day(-1), deal_value: 950000, first_contact_at: day(-30), qualification_status: 'qualified', platform: 'snapchat', campaign_name: 'رواق' } as Lead
    const { rerender } = render(<LeadBrief lead={won} appointments={[appt({})]} />)
    const steps = screen.getByTestId('brief-journey')
    expect(['ad', 'received', 'contact', 'qualify', 'visit', 'revenue'].map((k) => steps.querySelector(`[data-step="${k}"]`)?.getAttribute('data-state'))).toEqual(['done', 'done', 'done', 'done', 'done', 'done'])
    expect(steps.querySelector('[data-step="revenue"]')?.textContent).toMatch(/950/)
    rerender(<LeadBrief lead={won} appointments={[appt({})]} revenueHidden />)
    expect(screen.getByTestId('brief-journey').querySelector('[data-step="revenue"]')?.textContent).not.toMatch(/950/)
  })

  it('shows a lost customer with the reason where the revenue would be', () => {
    const lost = { ...legacy, status: 'lost', lost_at: day(-2), lost_reason: { id: 'r', label: 'السعر' } } as Lead
    render(<LeadBrief lead={lost} appointments={[]} />)
    const step = screen.getByTestId('brief-journey').querySelector('[data-step="revenue"]')
    expect(step?.getAttribute('data-state')).toBe('lost')
    expect(step?.textContent).toContain('السعر')
  })
})
