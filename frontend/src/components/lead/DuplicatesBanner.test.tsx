import { describe, expect, it, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { DuplicatesBanner } from './DuplicatesBanner'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', () => ({
  fetchDuplicates: vi.fn(),
  mergeLead: vi.fn(),
}))

const { fetchDuplicates, mergeLead } = await import('@/features/leads')

describe('DuplicatesBanner', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.mocked(fetchDuplicates).mockResolvedValue({
      duplicates: [{ id: 'dup-1', name: 'عميل مكرر', phone: '0551234567', email: null, status: 'new', platform: 'meta', campaign: null, created_at: '2026-12-01T10:00:00Z', reasons: ['phone'] }],
    } as never)
    vi.mocked(mergeLead).mockResolvedValue({} as never)
  })

  it('stays out of the way when there is nothing to suggest', async () => {
    vi.mocked(fetchDuplicates).mockResolvedValue({ duplicates: [] } as never)
    renderWithProviders(<DuplicatesBanner leadId="keep-1" onMerged={vi.fn()} />)

    await waitFor(() => expect(fetchDuplicates).toHaveBeenCalled())
    expect(screen.queryByTestId('duplicates-banner')).toBeNull()
  })

  it('asks twice, then folds the record in and refreshes every list that showed it', async () => {
    const user = userEvent.setup()
    const onMerged = vi.fn()
    const { queryClient } = renderWithProviders(<DuplicatesBanner leadId="keep-1" onMerged={onMerged} />)
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries')

    await user.click(await screen.findByTestId('duplicates-review'))
    await user.click(await screen.findByTestId('duplicate-merge'))
    expect(mergeLead).not.toHaveBeenCalled()
    await user.click(screen.getByTestId('duplicate-confirm'))

    await waitFor(() => expect(mergeLead).toHaveBeenCalledWith('keep-1', 'dup-1'))
    await waitFor(() => expect(onMerged).toHaveBeenCalled())
    const keys = invalidate.mock.calls.map((call) => JSON.stringify((call[0] as { queryKey: unknown[] }).queryKey))
    expect(keys).toEqual(expect.arrayContaining([JSON.stringify(['leads']), JSON.stringify(['pipeline']), JSON.stringify(['dashboard'])]))
  })
})
