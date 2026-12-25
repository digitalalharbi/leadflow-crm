import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LeadBrief } from './LeadBrief'
import { dueChoices, suggestionsFor } from './LeadSuggest'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import type { Lead, LeadAppointment } from '@/types/api'

vi.mock('@/features/leads', () => ({ fetchSameNumber: vi.fn(), changeLeadStatus: vi.fn() }))
vi.mock('@/features/work', () => ({ recordOutcome: vi.fn() }))
vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), apiPost: vi.fn() }))

const { fetchSameNumber, changeLeadStatus } = await import('@/features/leads')
const { recordOutcome } = await import('@/features/work')
const { apiPost } = await import('@/lib/api')

const day = (n: number) => new Date(Date.now() + n * 86_400_000).toISOString()
const appt = (over: Partial<LeadAppointment>): LeadAppointment => ({ id: 'a', scheduled_at: day(-3), duration_minutes: 60, status: 'completed', location: null, notes: null, outcome_note: null, is_past: true, ...over })

/** A lead exactly as an old workspace holds it: almost everything empty. */
const legacy = { id: 'l', full_name: '', phone: null, status: 'new', temperature: 'cold', platform: null, campaign_name: null, created_at: day(-400), first_contact_at: null, last_contact_at: null, won_at: null, lost_at: null, deal_value: null, lost_reason: null, qualification_status: undefined, is_overdue: false, sla: null, re_engaged_count: undefined } as unknown as Lead

describe('lead brief', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.mocked(fetchSameNumber).mockResolvedValue({ items: [], total: 0, can_merge: false })
  })

  it('reads an old lead with nothing filled in without a raw key, NaN or a crash', () => {
    renderWithProviders(<LeadBrief lead={legacy} appointments={[]} />)
    const card = screen.getByTestId('lead-brief')
    expect(card.textContent).not.toMatch(/leadBrief\.|NaN|undefined|null/)
    expect(within(card).getByTestId('brief-journey').querySelectorAll('li')).toHaveLength(6)
    expect(card.querySelector('[data-step="contact"]')?.getAttribute('data-state')).toBe('pending')
    expect(card.querySelector('[data-step="revenue"]')?.textContent).toContain('—')
  })

  it('explains why now from the record: a missed first contact, a broken promise, heat, the source and earlier visits', () => {
    const lead = { ...legacy, sla: { target_minutes: 15, elapsed_minutes: 95, breached: true }, is_overdue: true, temperature: 'hot', is_priority: true, platform: 'meta', campaign_name: 'حملة رواق', re_engaged_count: 2 } as Lead
    renderWithProviders(<LeadBrief lead={lead} appointments={[appt({}), appt({ id: 'b', status: 'cancelled' })]} />)
    const reasons = screen.getByTestId('brief-reasons').textContent ?? ''
    expect(reasons).toContain('حملة رواق')
    expect(screen.getByTestId('brief-reasons').querySelectorAll('[data-tone="bad"]').length).toBeGreaterThanOrEqual(3)
    expect(reasons).toMatch(/1/)
    expect(screen.getByTestId('lead-brief').querySelector('[data-step="contact"]')?.getAttribute('data-state')).toBe('late')
  })

  it('draws the whole path to revenue for a won customer and hides the amount from someone who may not see revenue', () => {
    const won = { ...legacy, status: 'won', won_at: day(-1), deal_value: 950000, first_contact_at: day(-30), qualification_status: 'qualified', platform: 'snapchat', campaign_name: 'رواق' } as Lead
    const { rerender } = renderWithProviders(<LeadBrief lead={won} appointments={[appt({})]} />)
    const steps = screen.getByTestId('brief-journey')
    expect(['ad', 'received', 'contact', 'qualify', 'visit', 'revenue'].map((k) => steps.querySelector(`[data-step="${k}"]`)?.getAttribute('data-state'))).toEqual(['done', 'done', 'done', 'done', 'done', 'done'])
    expect(steps.querySelector('[data-step="revenue"]')?.textContent).toMatch(/950/)
    rerender(<LeadBrief lead={won} appointments={[appt({})]} revenueHidden />)
    expect(screen.getByTestId('brief-journey').querySelector('[data-step="revenue"]')?.textContent).not.toMatch(/950/)
  })

  it('shows a lost customer with the reason where the revenue would be', () => {
    const lost = { ...legacy, status: 'lost', lost_at: day(-2), lost_reason: { id: 'r', label: 'السعر' } } as Lead
    renderWithProviders(<LeadBrief lead={lost} appointments={[]} />)
    const step = screen.getByTestId('brief-journey').querySelector('[data-step="revenue"]')
    expect(step?.getAttribute('data-state')).toBe('lost')
    expect(step?.textContent).toContain('السعر')
  })

  it('suggests only what applies, each tied to a reason from the record', () => {
    const hot = { ...legacy, temperature: 'hot', status: 'new', next_follow_up_at: null } as Lead
    const keys = suggestionsFor(hot, [{ key: 'hot', tone: 'warn', text: 'اهتمام مرتفع' }]).map((s) => s.key)
    expect(keys).toEqual(['qualify', 'followup', 'outcome'])
    expect(suggestionsFor(hot, [{ key: 'hot', tone: 'warn', text: 'اهتمام مرتفع' }])[0]?.why?.key).toBe('hot')
    // Promised, qualified, on time: only the result of the contact is left to record.
    const calm = { ...legacy, qualification_status: 'qualified', next_follow_up_at: day(2), is_overdue: false } as Lead
    expect(suggestionsFor(calm, []).map((s) => s.key)).toEqual(['outcome'])
    // A closed lead is offered nothing.
    expect(suggestionsFor({ ...legacy, status: 'won' } as Lead, [])).toEqual([])
    expect(suggestionsFor({ ...legacy, status: 'lost' } as Lead, [])).toEqual([])
  })

  it('offers the follow-up times as this evening or two hours on, tomorrow morning and three days on', () => {
    const noon = new Date(2026, 11, 25, 12, 0, 0)
    const late = new Date(2026, 11, 25, 17, 50, 0)
    expect(dueChoices(noon).today.getHours()).toBe(18)
    expect(dueChoices(late).today.getTime()).toBe(late.getTime() + 2 * 3_600_000)
    expect(dueChoices(noon).tomorrow.getDate()).toBe(26)
    expect(dueChoices(noon).three.getDate()).toBe(28)
  })

  it('does nothing until the person approves, then sets the follow-up with the reason as its note', async () => {
    vi.mocked(apiPost).mockResolvedValue({} as never)
    const lead = { ...legacy, id: 'lead-9', is_overdue: true, temperature: 'cold' } as Lead
    renderWithProviders(<LeadBrief lead={lead} appointments={[]} />)
    await userEvent.click(screen.getByTestId('suggest-followup'))
    expect(apiPost).not.toHaveBeenCalled()
    expect(screen.getByTestId('suggest-dialog').textContent).toContain('وعد متابعة متأخر')
    await userEvent.click(screen.getByTestId('suggest-approve'))
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/follow-ups', expect.objectContaining({ lead_id: 'lead-9', note: 'وعد متابعة متأخر' })))
  })

  it('qualifies and records a result only after approval', async () => {
    vi.mocked(changeLeadStatus).mockResolvedValue({} as never)
    vi.mocked(recordOutcome).mockResolvedValue({} as never)
    const lead = { ...legacy, id: 'lead-8', temperature: 'hot' } as Lead
    renderWithProviders(<LeadBrief lead={lead} appointments={[]} />)
    await userEvent.click(screen.getByTestId('suggest-qualify'))
    await userEvent.click(screen.getByTestId('suggest-approve'))
    await waitFor(() => expect(changeLeadStatus).toHaveBeenCalledWith('lead-8', 'qualified'))
    await userEvent.click(await screen.findByTestId('suggest-outcome'))
    await userEvent.click(within(screen.getByTestId('suggest-dialog')).getByTestId('suggest-outcome-no_answer'))
    await userEvent.click(screen.getByTestId('suggest-approve'))
    await waitFor(() => expect(recordOutcome).toHaveBeenCalledWith(expect.objectContaining({ lead_id: 'lead-8', outcome: 'no_answer' })))
  })

  it('lists the other records on the number, with why they match, not only a count', async () => {
    vi.mocked(fetchSameNumber).mockResolvedValue({
      items: [{ id: 'd1', name: 'عميل ثاني', phone: '+966512345678', email: null, status: 'new', platform: null, campaign: null, created_at: null, reasons: ['phone'] }],
      total: 3, can_merge: false,
    })
    renderWithProviders(<LeadBrief lead={legacy} appointments={[]} />)
    const list = await screen.findByTestId('same-number')
    expect(list.textContent).toContain('عميل ثاني')
    expect(list.textContent).toContain('نفس الجوال')
    expect(list.textContent).toContain('3')
    expect(within(list).getByRole('link').getAttribute('href')).toBe('/leads/d1')
  })

  it('draws no list when nothing else carries the number', async () => {
    renderWithProviders(<LeadBrief lead={legacy} appointments={[]} />)
    await waitFor(() => expect(fetchSameNumber).toHaveBeenCalled())
    expect(screen.queryByTestId('same-number')).toBeNull()
  })
})
