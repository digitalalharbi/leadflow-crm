import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { QualifyChips } from './QualifyChips'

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
