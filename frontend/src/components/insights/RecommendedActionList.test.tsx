import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const step = vi.fn((id: string, kind: string) => Promise.resolve({ action: { id, kind } }))
const base = { signal_kind: 'anomaly', signal_ref: null, reason: 'ارتفع المتأخر', owner_role: 'sales_manager', owner_user_id: null, metric: 'unassigned', measured_at: null, created_at: null }

vi.mock('@/features/recommendedActions', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/recommendedActions')>()),
  fetchRecommendedActions: () => Promise.resolve({ actions: [
    { ...base, id: 'p', action: 'assign_leads', sensitive: false, status: 'proposed', baseline: null, after: null },
    { ...base, id: 'e', action: 'follow_up', sensitive: false, status: 'executed', baseline: 10, after: 4 },
    { ...base, id: 'd', action: 'pause_campaign', sensitive: true, status: 'dismissed', baseline: null, after: null },
  ] }),
  stepRecommendedAction: (id: string, kind: string) => step(id, kind),
}))

import { RecommendedActionList } from './RecommendedActionList'

describe('RecommendedActionList', () => {
  beforeEach(async () => { step.mockClear(); await i18n.changeLanguage('ar') })

  it('shows the next step per status, before to after as one figure, and hides the dismissed', async () => {
    renderWithProviders(<RecommendedActionList />)
    await screen.findByTestId('recommended-p')
    expect(screen.queryByTestId('recommended-d')).toBeNull()
    expect(screen.getByTestId('recommended-p')).toHaveTextContent('—')
    expect(screen.getByTestId('recommended-e')).toHaveTextContent('10')
    expect(screen.getByTestId('recommended-e')).toHaveTextContent('4')
    expect(screen.getByTestId('recommended-measure-e')).toBeInTheDocument()

    fireEvent.click(screen.getByTestId('recommended-approve-p'))
    await waitFor(() => expect(step).toHaveBeenCalledWith('p', 'approve'))
  })

  it('refreshes the campaign advice after a step, so the marketing list never shows a decision that was already made', async () => {
    const { queryClient } = renderWithProviders(<RecommendedActionList />)
    const spy = vi.spyOn(queryClient, 'invalidateQueries')
    await screen.findByTestId('recommended-p')

    fireEvent.click(screen.getByTestId('recommended-approve-p'))
    await waitFor(() => expect(spy).toHaveBeenCalledWith({ queryKey: ['campaign-advice'] }))
    expect(spy).toHaveBeenCalledWith({ queryKey: ['recommended-actions'] })
  })
})
