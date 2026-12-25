import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { CampaignAdviceList } from './CampaignAdviceList'

const { advice, propose, approve } = vi.hoisted(() => ({
  advice: { data: [
    { campaign: { id: 'c1', name: 'مزعجة', platform: 'snapchat' }, what: { leads: 12, qualified: 1, rate: 8.3, base: 41 }, why: 'low_quality', action: 'pause_campaign', metric: 'wrong_fit', recommended: null, state: 'advice', impact: null },
    { campaign: { id: 'c2', name: 'تنتظر', platform: 'meta' }, what: { leads: 20, qualified: 2, rate: 10, base: 41 }, why: 'low_quality', action: 'pause_campaign', metric: 'wrong_fit', recommended: { id: 'r2', status: 'proposed', proposed_by: 'مشرف', decided_by: null, executed_by: null, baseline: null, after: null }, state: 'waiting', impact: null },
    { campaign: { id: 'c3', name: 'منتهية', platform: 'tiktok' }, what: { leads: 14, qualified: 1, rate: 7.1, base: 41 }, why: 'low_quality', action: 'pause_campaign', metric: 'wrong_fit', recommended: { id: 'r3', status: 'executed', proposed_by: 'مشرف', decided_by: 'مدير', executed_by: 'مدير', baseline: 3, after: 1 }, state: 'done', impact: { since: '2026-12-20T00:00:00Z', before: { leads: 14, qualified: 1, rate: 7.1 }, after: { leads: 0, qualified: 0, rate: null } } },
  ] },
  propose: vi.fn(), approve: vi.fn(),
}))

vi.mock('@/features/campaignAdvice', () => ({
  useCampaignAdvice: () => advice,
  useAdviceStep: () => ({ propose: { mutate: propose, isPending: false }, approve: { mutate: approve, isPending: false }, execute: { mutate: vi.fn(), isPending: false } }),
}))

describe('campaign advice', () => {
  it('each row offers the one next step of its state, and a finished one shows before and after with no invented zero', () => {
    render(<CampaignAdviceList range={{}} />)
    const rows = screen.getAllByTestId('advice-row')
    expect(rows).toHaveLength(3)

    fireEvent.click(screen.getByTestId('advice-propose'))
    expect(propose).toHaveBeenCalledWith(expect.objectContaining({ campaignId: 'c1', metric: 'wrong_fit' }), expect.anything())

    fireEvent.click(screen.getByTestId('advice-approve'))
    expect(approve).toHaveBeenCalledWith('r2', expect.anything())

    expect(rows[2].textContent).toContain('7.1')
    expect(rows[2].textContent).toContain('—')
    expect(rows[2].querySelector('button')).toBeNull()
  })
})
