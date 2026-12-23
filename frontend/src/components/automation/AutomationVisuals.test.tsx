import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { DryRunPanel } from './DryRunPanel'
import { RetryTimeline } from './RetryTimeline'
import { RuleFlowBoard } from './RuleFlowBoard'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import type { AutomationRule, DryRun, HistoryEntry } from '@/features/automation'

const dryRun: DryRun = {
  lead: { id: 'l-1', name: 'سعد', status: 'new' },
  trigger: 'lead.created',
  mode: 'auto',
  match: 'all',
  conditions: [
    { index: 0, passed: true, group: null, field: 'score', operator: 'greater_than', value: 50, reason: null },
    { index: 1, passed: false, group: null, field: 'city', operator: 'equals', value: 'جدة', reason: 'x' },
  ],
  matched: false,
  branch: 'none',
  steps: [],
  cap: { cap: 10, used: 10, left: 0, reached: true },
  lead_closed: false,
  sends_nothing: true,
}

vi.mock('@/features/automation', async (original) => ({
  ...(await original<typeof import('@/features/automation')>()),
  dryRunRule: vi.fn(async () => ({ dry_run: dryRun })),
}))
vi.mock('@/features/leads', () => ({
  fetchLeads: vi.fn(async () => ({ data: [{ id: 'l-1', full_name: 'سعد' }, { id: 'l-2', full_name: 'نورة' }], meta: undefined })),
}))

const rule = {
  id: 'r-1', name: 'قاعدة', trigger: 'lead.created', is_enabled: true, priority: 100, stops_processing: false,
  conditions: [{ field: 'score', operator: 'greater_than', value: 50 }, { field: 'city', operator: 'equals', value: 'جدة' }],
  actions: [{ type: 'add_tag' }, { type: 'add_note', delay_minutes: 60 }],
  times_matched: 0, last_matched_at: null, runs_count: 0, created_at: null,
  daily_action_cap: 10, cap_today: { cap: 10, used: 4, left: 6 },
} as unknown as AutomationRule

describe('rule board and dry run', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('draws trigger, conditions and actions with the day\'s cap', () => {
    renderWithProviders(<RuleFlowBoard rule={rule} />)

    expect(screen.getByTestId('rule-board-trigger')).toBeInTheDocument()
    expect(screen.getByTestId('rule-board-condition-1')).toBeInTheDocument()
    expect(screen.getByTestId('rule-board-action-a-1')).toBeInTheDocument()
    expect(screen.getByTestId('rule-board-cap')).toHaveTextContent('4/10')
  })

  it('marks each condition passed or failed and says nothing runs when the rule does not match', () => {
    renderWithProviders(<RuleFlowBoard rule={rule} run={dryRun} />)

    expect(screen.getByTestId('rule-board-condition-0')).toHaveAttribute('data-passed', 'true')
    expect(screen.getByTestId('rule-board-condition-1')).toHaveAttribute('data-passed', 'false')
    expect(screen.getByTestId('rule-board-nothing')).toBeInTheDocument()
  })

  it('picks a lead by chip, then shows the verdict on the board', async () => {
    const user = userEvent.setup()
    renderWithProviders(<DryRunPanel rule={rule} />)

    await user.click(await screen.findByTestId('dry-run-lead-l-1'))

    const verdict = await screen.findByTestId('dry-run-verdict')
    await waitFor(() => expect(verdict).toHaveAttribute('data-matched', 'false'))
    expect(screen.getByTestId('dry-run-board-condition-1')).toHaveAttribute('data-passed', 'false')
    expect(screen.queryByRole('combobox')).not.toBeInTheDocument()
  })

  it('shows the failed tries, the waiting one and the unused ones as a track', () => {
    const entry = {
      id: 'h-1', at: '2026-12-23T10:00:00Z', result: 'waiting', attempts: 3, next_retry_at: '2026-12-23T13:00:00Z', failure_group: 'provider_error',
      attempt_trail: [{ attempt: 1, at: '2026-12-23T09:00:00Z', group: 'provider_error' }, { attempt: 2, at: '2026-12-23T09:05:00Z', group: 'rate_limited' }],
    } as unknown as HistoryEntry
    renderWithProviders(<RetryTimeline entry={entry} time={(iso) => String(iso)} />)

    expect(['1', '2', '3', '4'].map((n) => screen.getByTestId(`retry-node-${n}`).getAttribute('data-state'))).toEqual(['failed', 'failed', 'pending', 'unused'])
  })

  it('shows the try that finally went through', () => {
    const entry = { id: 'h-2', at: '2026-12-23T10:00:00Z', result: 'completed', attempts: 2, attempt_trail: [{ attempt: 1, at: '2026-12-23T09:00:00Z', group: 'provider_error' }] } as unknown as HistoryEntry
    renderWithProviders(<RetryTimeline entry={entry} time={(iso) => String(iso)} />)

    expect(['1', '2'].map((n) => screen.getByTestId(`retry-node-${n}`).getAttribute('data-state'))).toEqual(['failed', 'ok'])
  })

  it('names the final failure from the classified reason when no group was stored', () => {
    const entry = { id: 'h-3', at: '2026-12-23T10:00:00Z', result: 'failed', attempts: 1, failure_group: null, reason: { group: 'invalid_number', kind: 'delivery', actor: 'none' }, description: 'رقم غير صالح', attempt_trail: [] } as unknown as HistoryEntry
    renderWithProviders(<RetryTimeline entry={entry} time={(iso) => String(iso)} />)

    const node = screen.getByTestId('retry-node-1')
    expect(node.getAttribute('data-state')).toBe('failed')
    expect(node.textContent).toContain(i18n.t('messaging.reason.invalid_number'))
    expect(node.getAttribute('title')).toContain('رقم غير صالح')
  })
})
