import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { CampaignAdviceList } from './CampaignAdviceList'

const { advice, propose } = vi.hoisted(() => {
  const row = (level: string, id: string, name: string, over: Record<string, unknown> = {}) => ({
    level, subject: { id, name, platform: null }, what: { leads: 12, qualified: 1, rate: 8.3, base: 41 }, why: 'low_quality',
    action: level === 'campaign' ? 'pause_campaign' : 'review_source', metric: 'wrong_fit', recommended: null, state: 'advice', impact: null, ...over,
  })

  return {
    advice: { data: [
      row('campaign', 'c1', 'مزعجة'),
      row('source', 'snapchat', 'snapchat'),
      row('ad', 'a1', 'إعلان مزعج'),
      row('campaign', 'c2', 'تنتظر', { state: 'waiting', recommended: { id: 'r2', status: 'proposed' } }),
      row('campaign', 'c3', 'منتهية', { state: 'done', recommended: { id: 'r3', status: 'executed' }, impact: { since: '2026-12-20T00:00:00Z', before: { leads: 14, qualified: 1, rate: 7.1 }, after: { leads: 0, qualified: 0, rate: null } } }),
    ] },
    propose: vi.fn(),
  }
})

vi.mock('@/features/campaignAdvice', () => ({ useCampaignAdvice: () => advice, useAdviceStep: () => ({ propose: { mutate: propose, isPending: false } }) }))
vi.mock('@/components/insights/RecommendedActionList', () => ({ RecommendedActionList: () => <div data-testid="shared-actions" /> }))

describe('campaign advice', () => {
  it('proposes a campaign, a source and an ad on their own action, leaves waiting ones to the shared list, and shows a finished effect with no invented zero', () => {
    render(<CampaignAdviceList range={{}} />)
    const rows = screen.getAllByTestId('advice-row')
    expect(rows).toHaveLength(4)
    expect(screen.getByTestId('shared-actions')).toBeTruthy()
    expect(screen.queryByText('تنتظر')).toBeNull()

    const buttons = screen.getAllByTestId('advice-propose')
    expect(buttons).toHaveLength(3)
    fireEvent.click(buttons[0])
    expect(propose).toHaveBeenLastCalledWith(expect.objectContaining({ ref: 'c1', action: 'pause_campaign', metric: 'wrong_fit' }), expect.anything())
    fireEvent.click(buttons[1])
    expect(propose).toHaveBeenLastCalledWith(expect.objectContaining({ ref: 'snapchat', action: 'review_source' }), expect.anything())
    fireEvent.click(buttons[2])
    expect(propose).toHaveBeenLastCalledWith(expect.objectContaining({ ref: 'a1', action: 'review_source' }), expect.anything())

    expect(rows[3].textContent).toContain('7.1')
    expect(rows[3].textContent).toContain('—')
    expect(rows[3].querySelector('button')).toBeNull()
  })
})
