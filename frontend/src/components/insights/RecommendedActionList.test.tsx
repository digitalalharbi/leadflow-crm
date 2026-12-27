import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const step = vi.fn((id: string, kind: string) => Promise.resolve({ action: { id, kind } }))
const base = { signal_kind: 'anomaly', signal_ref: null, reason: 'ارتفع المتأخر', owner_role: 'sales_manager', owner_user_id: null, metric: 'unassigned', scope_kind: null, scope_ref: null, improved: null, measured_at: null, created_at: null }

vi.mock('@/features/recommendedActions', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/recommendedActions')>()),
  fetchRecommendedActions: () => Promise.resolve({ actions: [
    { ...base, id: 'p', action: 'assign_leads', sensitive: false, status: 'proposed', baseline: null, after: null, why: { source: 'assignment_delay', confidence: 'medium', period: { from: '2026-12-01', to: '2026-12-14' }, evidence: { observed: 4, expected: 0, sample: 4 }, link: '/leads?assigned_to=unassigned' } },
    { ...base, id: 'e', action: 'follow_up', sensitive: false, status: 'executed', baseline: 10, after: 4, improved: true, scope_kind: 'campaign', scope_ref: 'c-9' },
    { ...base, id: 'd', action: 'pause_campaign', sensitive: true, status: 'dismissed', baseline: null, after: null },
  ] }),
  fetchRecommendationImpact: () => Promise.resolve({ impact: { causal: false, proposed: 3, accepted: 1, executed: 1, dismissed: 1, acceptance_pct: null, execution_pct: 100, measured: 1, moved_right: 1, unchanged: 0, moved_wrong: 0 } }),
  stepRecommendedAction: (id: string, kind: string) => step(id, kind),
}))

import { RecommendedActionList } from './RecommendedActionList'

describe('RecommendedActionList', () => {
  beforeEach(async () => { step.mockClear(); await i18n.changeLanguage('ar') })

  it('shows the next step per status, before to after as one figure, and hides the dismissed', async () => {
    renderWithProviders(<RecommendedActionList />)
    await screen.findByTestId('recommended-p')
    expect(screen.queryByTestId('recommended-d')).toBeNull()
    expect(screen.getByTestId('recommended-e')).toHaveTextContent('10')
    expect(screen.getByTestId('recommended-e')).toHaveTextContent('4')
    expect(screen.getByTestId('recommended-e-action')).toBeInTheDocument()
    expect(screen.getByTestId('recommended-e-impact')).toHaveAttribute('data-status', 'improved')
    expect(screen.queryByTestId('recommended-p-impact')).toBeNull()

    fireEvent.click(screen.getByTestId('recommended-p-action'))
    await waitFor(() => expect(step).toHaveBeenCalledWith('p', 'approve'))
  })

  it('names a channel action in words, never by its key', async () => {
    expect(i18n.t('recommended.action.retry_sync')).not.toBe('recommended.action.retry_sync')
    expect(i18n.t('recommended.action.reconnect_channel')).not.toBe('recommended.action.reconnect_channel')
    expect(i18n.t('recommended.action.fix_channel')).not.toBe('recommended.action.fix_channel')
  })

  it('filters by what the action was measured over with chips, offering only scopes that exist', async () => {
    renderWithProviders(<RecommendedActionList />)
    await screen.findByTestId('recommended-p')
    expect(screen.queryByTestId('recommended-scope-source')).toBeNull()
    fireEvent.click(screen.getByTestId('recommended-scope-campaign'))
    expect(screen.queryByTestId('recommended-p')).toBeNull()
    expect(screen.getByTestId('recommended-e')).toHaveTextContent('c-9')
    fireEvent.click(screen.getByTestId('recommended-scope-default'))
    expect(screen.getByTestId('recommended-p')).toBeInTheDocument()
  })

  it('refreshes the campaign advice after a step, so the marketing list never shows a decision that was already made', async () => {
    const { queryClient } = renderWithProviders(<RecommendedActionList />)
    const spy = vi.spyOn(queryClient, 'invalidateQueries')
    await screen.findByTestId('recommended-p')

    fireEvent.click(screen.getByTestId('recommended-p-action'))
    await waitFor(() => expect(spy).toHaveBeenCalledWith({ queryKey: ['campaign-advice'] }))
    expect(spy).toHaveBeenCalledWith({ queryKey: ['recommended-actions'] })
  })

  it('counts what became of the cards with chips over the cards shown, and a missing rate is a dash', async () => {
    renderWithProviders(<RecommendedActionList />)
    await screen.findByTestId('recommended-p')
    await waitFor(() => expect(screen.getByTestId('recommended-acceptance')).toHaveTextContent('—'))
    expect(screen.getByTestId('recommended-view-better')).toHaveTextContent('1')
    expect(screen.getByTestId('recommended-view-worse')).toHaveTextContent('0')
    fireEvent.click(screen.getByTestId('recommended-view-better'))
    expect(screen.queryByTestId('recommended-p')).toBeNull()
    expect(screen.getByTestId('recommended-e')).toBeInTheDocument()
  })

  it('shows why a card exists: confidence, the counts it saw and the list behind it, and nothing when there is no finding', async () => {
    renderWithProviders(<RecommendedActionList />)
    await screen.findByTestId('recommended-p')
    expect(screen.getByTestId('recommended-why-p')).toHaveTextContent('4')
    expect(screen.getByTestId('recommended-why-p').querySelector('[data-confidence="medium"]')).not.toBeNull()
    expect(screen.getByTestId('recommended-why-link-p')).toHaveAttribute('href', '/leads?assigned_to=unassigned')
    expect(screen.queryByTestId('recommended-why-e')).toBeNull()
  })
})
