import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { CampaignAdviceList } from './CampaignAdviceList'

const { advice, propose } = vi.hoisted(() => {
  const row = (level: string, id: string, name: string, over: Record<string, unknown> = {}) => ({
    level, subject: { id, name, platform: null }, what: { leads: 12, qualified: 1, rate: 8.3, base: 41 }, why: 'low_quality',
    action: level === 'campaign' ? 'pause_campaign' : 'review_source', metric: 'wrong_fit', recommended: null, state: 'advice', href: `/leads?campaign_ref=${id}&date_from=2026-11-27&date_to=2026-12-26`, scope: { kind: level, ref: id === 'snapchat' ? 'snapchat' : `x-${id}` }, ...over,
  })

  return {
    advice: { data: [
      row('campaign', 'c1', 'مزعجة'),
      row('source', 'snapchat', 'snapchat'),
      row('ad', 'a1', 'إعلان مزعج'),
      row('campaign', 'c2', 'تنتظر', { state: 'waiting', recommended: { id: 'r2', status: 'proposed' } }),
      row('campaign', 'c3', 'منتهية', { state: 'done', recommended: { id: 'r3', status: 'executed', baseline: 14, after: null } }),
      row('source', 'tiktok', 'tiktok', { scope: null }),
      row('budget', 'w1', 'ضعيفة', { action: 'shift_budget', scope: { kind: 'campaign', ref: 'x-w1' }, to: { id: 's1', name: 'قوية', platform: null, rate: 80 } }),
    ] },
    propose: vi.fn(),
  }
})

vi.mock('@/features/campaignAdvice', () => ({ useCampaignAdvice: () => advice, useAdviceStep: () => ({ propose: { mutate: propose, isPending: false } }) }))
vi.mock('@/components/insights/RecommendedActionList', () => ({ RecommendedActionList: () => <div data-testid="shared-actions" /> }))

describe('campaign advice', () => {
  it('proposes a campaign, a source and an ad on their own action, leaves waiting ones to the shared list, and shows a finished effect with no invented zero', () => {
    render(<MemoryRouter><CampaignAdviceList range={{}} /></MemoryRouter>)
    const rows = screen.getAllByTestId('advice-row')
    expect(rows).toHaveLength(6)
    // Each row opens the leads it counted, over the same period.
    expect(rows[0].querySelector('a')).toHaveAttribute('href', '/leads?campaign_ref=c1&date_from=2026-11-27&date_to=2026-12-26')
    expect(screen.getByTestId('shared-actions')).toBeTruthy()
    expect(screen.queryByText('تنتظر')).toBeNull()

    const buttons = screen.getAllByTestId('advice-propose')
    expect(buttons).toHaveLength(4)
    fireEvent.click(buttons[0])
    expect(propose).toHaveBeenLastCalledWith(expect.objectContaining({ ref: 'c1', action: 'pause_campaign', metric: 'wrong_fit', scope: { kind: 'campaign', ref: 'x-c1' } }), expect.anything())
    fireEvent.click(buttons[1])
    expect(propose).toHaveBeenLastCalledWith(expect.objectContaining({ ref: 'snapchat', action: 'review_source', scope: { kind: 'source', ref: 'snapchat' } }), expect.anything())
    fireEvent.click(buttons[2])
    expect(propose).toHaveBeenLastCalledWith(expect.objectContaining({ ref: 'a1', action: 'review_source' }), expect.anything())

    // The finished one shows the server's own counts: 14 when it was decided, nothing yet after (a dash, never a zero).
    expect(rows[3].textContent).toContain('14')
    expect(rows[3].textContent).toContain('—')
    expect(rows[3].querySelector('button')).toBeNull()
    // A budget move names where it would go, and is proposed like any other action (it waits for a manager).
    expect(rows[5].textContent).toContain('ضعيفة ← قوية')
    fireEvent.click(rows[5].querySelector('button')!)
    expect(propose).toHaveBeenLastCalledWith(expect.objectContaining({ ref: 'w1', action: 'shift_budget', scope: { kind: 'campaign', ref: 'x-w1' } }), expect.anything())
    // Something with nothing to measure it on cannot be proposed.
    expect(rows[4].querySelector('button')).toBeNull()
  })
})
