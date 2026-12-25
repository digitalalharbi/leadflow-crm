import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { LeadsBoard } from './LeadsBoard'

const get = vi.fn()

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: (...args: unknown[]) => get(...args),
}))

const SEGMENTS = { all: 43, awaiting_contact: 5, overdue: 2, replied: 0, hot: 14, new_today: 14, unassigned: 1, hot_unassigned: 0, priority: 0, mine_today: 8, due_today: 3, qualified: 0 }
const OVERVIEW = {
  health: { total: 43, today: 14, awaiting_follow_up: 4, hot: 14, qualified: 0, qualified_rate: null, win_rate: null, avg_response_seconds: null },
  classification: [{ key: 'qualified', count: 12 }],
  sources: [{ key: 'meta', count: 13 }, { key: 'tiktok', count: 9 }],
  trend: [{ date: '2026-12-24', count: 3 }, { date: '2026-12-25', count: 5 }],
}
const QUALIFICATION = { counts: { qualified: 3, not_qualified: 2, needs_review: 7, unreachable: 1, unassessed: 5, open: 17 }, by_source: { rule: 6, manual: 4, none: 7 }, reasons: [{ reason: 'wrong_number', count: 2 }], rules_on: true }

function answer(path: string) {
  if (path === '/leads/segments') return Promise.resolve(SEGMENTS)
  if (path === '/leads/overview') return Promise.resolve(OVERVIEW)

  return Promise.resolve(QUALIFICATION)
}

describe('LeadsBoard', () => {
  beforeEach(async () => {
    get.mockReset()
    get.mockImplementation((path: string) => answer(path))
    await i18n.changeLanguage('ar')
  })

  it('draws each lane with the length of the list it opens, and pressing one sets that list as the filter', async () => {
    const onChange = vi.fn()
    renderWithProviders(<LeadsBoard query={{}} filters={{}} onChange={onChange} showUnassigned />)

    expect(await screen.findByTestId('segment-awaiting_contact-count')).toHaveTextContent(/5|٥/)
    fireEvent.click(screen.getByTestId('segment-awaiting_contact'))
    expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ awaiting_contact: true, page: 1 }))
  })

  it('marks the lane being read as pressed and keeps its number a card, not a bare button', async () => {
    renderWithProviders(<LeadsBoard query={{}} filters={{ awaiting_contact: true }} onChange={vi.fn()} showUnassigned />)

    const lane = await screen.findByTestId('lane-awaiting_contact')
    expect(lane.tagName).toBe('ARTICLE')
    expect(screen.getByTestId('segment-awaiting_contact')).toHaveAttribute('aria-pressed', 'true')
    expect(screen.getByTestId('segment-hot')).toHaveAttribute('aria-pressed', 'false')
  })

  it('keeps the qualification chips and their counts from the same rule the list uses', async () => {
    const onChange = vi.fn()
    renderWithProviders(<LeadsBoard query={{}} filters={{}} onChange={onChange} showUnassigned={false} />)

    expect(await screen.findByTestId('qboard-needs_review-count')).toHaveTextContent(/7|٧/)
    fireEvent.click(screen.getByTestId('qboard-needs_review'))
    expect(onChange).toHaveBeenCalledWith({ view: 'needs_review', page: 1 })
    expect(screen.getByTestId('qboard-reason-wrong_number')).toBeInTheDocument()
  })

  it('filters by platform from the source chips, and shows an absent rate as a dash rather than zero', async () => {
    const onChange = vi.fn()
    renderWithProviders(<LeadsBoard query={{}} filters={{}} onChange={onChange} showUnassigned={false} />)

    fireEvent.click(await screen.findByTestId('leads-source-chips-meta'))
    expect(onChange).toHaveBeenCalledWith({ platform: ['meta'], page: 1 })
    expect(screen.getByTestId('lk-conversion')).toHaveTextContent('—')
  })

  it('draws every list once, "all" and the hot leads nobody owns included, open or folded', async () => {
    renderWithProviders(<LeadsBoard query={{}} filters={{}} onChange={vi.fn()} showUnassigned />)

    expect(await screen.findAllByTestId('segment-all')).toHaveLength(1)
    fireEvent.click(screen.getByTestId('segments-more'))
    const ids = screen.getAllByTestId(/^segment-[a-z0-9_]+$/).map((el) => el.dataset.testid)
    expect(ids).toEqual([...new Set(ids)])
    expect(ids).toContain('segment-hot_unassigned')
  })

  it('hides the unassigned lane from people who cannot see every lead', async () => {
    renderWithProviders(<LeadsBoard query={{}} filters={{}} onChange={vi.fn()} showUnassigned={false} />)
    await screen.findByTestId('segment-hot')
    expect(screen.queryByTestId('segment-unassigned')).toBeNull()
  })
})
