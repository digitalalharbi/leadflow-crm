import { describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ActionHistory } from './ActionHistory'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'

describe('action history', () => {
  it('opens narrowed to the rule an alert linked to, exports with that filter, and the chip lifts it', async () => {
    const user = userEvent.setup()
    const get = vi.spyOn(api, 'apiGet').mockResolvedValue({ entries: [], meta: { current_page: 1, last_page: 1, total: 0 } } as never)
    const download = vi.spyOn(api, 'apiDownload').mockResolvedValue(undefined)

    renderWithProviders(<ActionHistory initialRule="11111111-1111-1111-1111-111111111111" />)

    await waitFor(() => expect(get).toHaveBeenCalledWith('/automation/history', { page: 1, rule: '11111111-1111-1111-1111-111111111111' }))
    expect(screen.getByTestId('history-rule-chip')).toBeInTheDocument()

    await user.click(screen.getByTestId('history-export'))
    expect(download).toHaveBeenCalledWith('/automation/history/export', { result: '', rule: '11111111-1111-1111-1111-111111111111', reason: '' }, 'automation-history.csv')

    await user.click(screen.getByTestId('history-rule-chip'))
    await waitFor(() => expect(screen.queryByTestId('history-rule-chip')).not.toBeInTheDocument())
  })
})

describe('run cards', () => {
  it('draws each run as a card with its stages, and a failed one stops at the action', async () => {
    const { runStages } = await import('./RunCard')
    expect(runStages('completed').map((s) => s.state)).toEqual(['done', 'done', 'done', 'done'])
    expect(runStages('skipped').map((s) => s.state)).toEqual(['done', 'stopped', 'unused', 'unused'])
    expect(runStages('failed').map((s) => s.state)).toEqual(['done', 'done', 'failed', 'failed'])
    expect(runStages('waiting').map((s) => s.state)).toEqual(['done', 'done', 'pending', 'unused'])
  })

  it('lists the entries as cards with a stage track and the decision buttons', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      entries: [{ id: 'r1', at: '2026-12-24T10:00:00Z', lead: { id: 'l1', name: 'عميل تجريبي', score: 50 }, rule: 'قاعدة', rule_id: 'x', action: 'send_whatsapp', action_words: 'واتساب', channel: 'whatsapp', mode: 'approve', before: null, after: null, result: 'needs_human', description: null, can_approve: true }],
      meta: { current_page: 1, last_page: 1, total: 1 },
    } as never)
    renderWithProviders(<ActionHistory />)
    expect(await screen.findByTestId('history-row')).toBeInTheDocument()
    expect(screen.getByTestId('run-stages')).toBeInTheDocument()
    expect(screen.getByTestId('stage-action')).toHaveAttribute('data-state', 'pending')
    expect(screen.getByTestId('history-approve')).toBeInTheDocument()
  })
})
