import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { QualifyChips } from './QualifyChips'
import { QualificationBoard } from './QualificationBoard'

const post = vi.fn()
const get = vi.fn()

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiPost: (...args: unknown[]) => post(...args),
  apiGet: (...args: unknown[]) => get(...args),
}))

describe('QualifyChips', () => {
  beforeEach(async () => {
    post.mockReset()
    get.mockReset()
    post.mockResolvedValue({ lead: {}, updated: 2, skipped: 0 })
    await i18n.changeLanguage('ar')
  })

  it('qualifies in one tap', async () => {
    renderWithProviders(<QualifyChips ids={['L1']} />)
    fireEvent.click(screen.getByTestId('qualify-yes'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/leads/L1/qualification/decision', { decision: 'qualified' }))
  })

  it('never sends "not qualified" without a reason: the reasons open first, and the tap on one is the send', async () => {
    renderWithProviders(<QualifyChips ids={['L1']} />)
    fireEvent.click(screen.getByTestId('qualify-no'))
    expect(post).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('qualify-reason-budget_mismatch'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/leads/L1/qualification/decision', { decision: 'not_qualified', reason: 'budget_mismatch' }))
  })

  it('decides for many leads at once through the bulk endpoint', async () => {
    renderWithProviders(<QualifyChips ids={['L1', 'L2']} />)
    fireEvent.click(screen.getByTestId('qualify-yes'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/qualification/bulk', { uuids: ['L1', 'L2'], decision: 'qualified' }))
  })

  it('does nothing with no lead chosen', () => {
    renderWithProviders(<QualifyChips ids={[]} />)
    expect(screen.getByTestId('qualify-yes')).toBeDisabled()
  })
})

describe('QualificationBoard', () => {
  beforeEach(async () => {
    get.mockReset()
    await i18n.changeLanguage('ar')
  })

  it('shows the counts and filters the list by the same rule when a chip is pressed', async () => {
    get.mockResolvedValue({ counts: { qualified: 3, not_qualified: 2, needs_review: 7, unassessed: 5, open: 17 }, by_source: { rule: 6, manual: 4, none: 7 }, reasons: [{ reason: 'wrong_number', count: 2 }], rules_on: true })
    const onChange = vi.fn()
    renderWithProviders(<QualificationBoard filters={{}} onChange={onChange} />)

    expect(await screen.findByTestId('qboard-needs_review-count')).toHaveTextContent(/7|٧/)
    fireEvent.click(screen.getByTestId('qboard-needs_review'))
    expect(onChange).toHaveBeenCalledWith({ view: 'needs_review', page: 1 })
    expect(screen.getByTestId('qboard-reason-wrong_number')).toBeInTheDocument()
  })
})
