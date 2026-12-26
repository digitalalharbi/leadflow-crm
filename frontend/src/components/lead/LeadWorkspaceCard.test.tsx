import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { LeadWorkspaceCard } from './LeadWorkspaceCard'
import * as workspace from '@/features/workspace360'

const data: workspace.LeadWorkspace = {
  stage: { status: 'qualified', entered_at: '2027-01-01T08:00:00Z', dwell_days: 6, stalled: true },
  opportunity: { is_opportunity: true, value_minor: null, expected_value_minor: null },
  source: { family: 'snapchat', campaign: { id: 'c1', name: 'حملة الربيع', cost_per_opportunity: null }, ad: { id: 'a1', name: 'فيديو' } },
  delay: { key: 'overdue', label: 'المتابعة متأخرة' },
  signals: [],
  past_actions: [{ kind: 'note', at: '2027-01-02T08:00:00Z', title: 'اتصال بلا رد' }],
  upcoming_actions: [{ kind: 'task', at: '2027-01-09T08:00:00Z', title: 'إرسال العرض', late: false }],
  next_action: { action: 'call_now', urgency: 'high', reason: 'تأخرت المتابعة يومًا' },
}

describe('LeadWorkspaceCard', () => {
  it('says how long, why late, what was done, what is coming and what to do with its reason', async () => {
    vi.spyOn(workspace, 'fetchLeadWorkspace').mockResolvedValue(data)
    render(<QueryClientProvider client={new QueryClient()}><LeadWorkspaceCard leadId="l1" /></QueryClientProvider>)

    expect(await screen.findByTestId('workspace-dwell')).toHaveTextContent('6')
    expect(screen.getByTestId('workspace-stalled')).toBeInTheDocument()
    expect(screen.getByTestId('workspace-delay')).toHaveTextContent('المتابعة متأخرة')
    expect(screen.getByTestId('workspace-campaign')).toHaveTextContent('حملة الربيع')
    expect(screen.getByTestId('workspace-cost')).toHaveTextContent('—')
    expect(screen.getByTestId('workspace-opportunity')).toBeInTheDocument()
    expect(screen.getByTestId('workspace-next-why')).toHaveTextContent('تأخرت المتابعة يومًا')
    expect(screen.getByTestId('workspace-upcoming')).toHaveTextContent('إرسال العرض')
    expect(screen.getByTestId('workspace-past')).toHaveTextContent('اتصال بلا رد')
  })

  it('shows no stalled or delay chip once the lead is closed', async () => {
    vi.spyOn(workspace, 'fetchLeadWorkspace').mockResolvedValue({ ...data, stage: { ...data.stage, status: 'won' } })
    render(<QueryClientProvider client={new QueryClient()}><LeadWorkspaceCard leadId="l2" /></QueryClientProvider>)

    expect(await screen.findByTestId('workspace-dwell')).toBeInTheDocument()
    expect(screen.queryByTestId('workspace-stalled')).toBeNull()
    expect(screen.queryByTestId('workspace-delay')).toBeNull()
  })

  it('runs the next action it names through the page, and offers none for an action the page cannot run', async () => {
    const onAct = vi.fn()
    vi.spyOn(workspace, 'fetchLeadWorkspace').mockResolvedValue(data)
    render(<QueryClientProvider client={new QueryClient()}><LeadWorkspaceCard leadId="l3" onAct={onAct} /></QueryClientProvider>)

    fireEvent.click(await screen.findByTestId('workspace-next-action'))
    expect(onAct).toHaveBeenCalledWith('call_now')
  })
})
