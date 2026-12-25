import { beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { RuleRow, neededServices, ruleState } from './RuleRow'
import { LiveMatch } from './LiveMatch'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import type { AutomationRule } from '@/features/automation'

const previewMatchNow = vi.fn()
vi.mock('@/features/automation', async (original) => ({
  ...(await original<typeof import('@/features/automation')>()),
  previewMatchNow: (...args: unknown[]) => previewMatchNow(...args),
}))

const rule = {
  id: 'r-1', name: 'الحارّون', trigger: 'lead.created', is_enabled: true, priority: 100, stops_processing: false, mode: 'auto',
  conditions: [{ field: 'temperature', operator: 'equals', value: 'hot' }],
  actions: [{ type: 'add_tag' }, { type: 'notify' }],
  times_matched: 0, last_matched_at: null, runs_count: 0, created_at: null,
} as unknown as AutomationRule

const noop = () => {}
const props = { onToggle: noop, onPreview: noop, onEdit: noop, onDuplicate: noop, onDelete: noop }

describe('RuleRow', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    previewMatchNow.mockReset()
  })

  it('reads its state from the rule: off, failing, at its ceiling, suggesting, running', () => {
    expect(ruleState({ ...rule, is_enabled: false })).toBe('off')
    expect(ruleState({ ...rule, stats: { applied: 1, failed: 2 }, last_run: { outcome: 'failed', at: '2026-12-01T00:00:00Z' } })).toBe('bad')
    expect(ruleState({ ...rule, cap_today: { cap: 5, used: 5, left: 0 } })).toBe('hold')
    expect(ruleState({ ...rule, mode: 'recommend' })).toBe('hold')
    expect(ruleState(rule)).toBe('ok')
  })

  it('shows a dash, never zero, until the count arrives, and links to the very list it counted', () => {
    renderWithProviders(<RuleRow rule={rule} match={null} {...props} />)
    const chip = screen.getByTestId('rule-match-r-1')
    expect(chip.textContent).toContain('—')
    expect(chip.getAttribute('href')).toBe('/leads?rule_match=r-1')
  })

  it('shows the measured count, with a plus when the scan was bounded', () => {
    renderWithProviders(<RuleRow rule={rule} match={{ count: 12, capped: true }} {...props} />)
    expect(screen.getByTestId('rule-match-r-1').textContent).toContain('12+')
  })

  it('a rule that writes to a channel that is not connected waits, and says which and where to connect it', () => {
    expect(neededServices({ actions: [{ type: 'add_tag' }, { type: 'send_whatsapp' }, { type: 'send_email' }] } as never)).toEqual(['whatsapp', 'email'])
    expect(neededServices({ actions: [{ type: 'notify' }] } as never)).toEqual([])
    // Its failures are the workspace's set-up, so it is not painted red whatever the history says.
    expect(ruleState({ ...rule, stats: { applied: 0, failed: 3 }, last_run: { outcome: 'failed', at: '2026-12-01T00:00:00Z' } }, ['whatsapp'])).toBe('hold')
    expect(ruleState({ ...rule, is_enabled: false }, ['whatsapp'])).toBe('off')
    renderWithProviders(<RuleRow rule={rule} waiting={['whatsapp']} {...props} />)
    expect(screen.getByTestId('rule-waiting-r-1').getAttribute('href')).toBe('/integrations')
    expect(screen.getByTestId('rule-row-r-1').getAttribute('data-state')).toBe('hold')
  })

  it('names the live rule it can collide with, and a paused rule shows no warning', () => {
    const conflicts = [{ kind: 'duplicate_message' as const, audience: 'same_audience' as const, channel: 'whatsapp' as const, with: { id: 'r-2', name: 'ترحيب ثانٍ' } }]
    renderWithProviders(<RuleRow rule={{ ...rule, conflicts }} {...props} />)
    expect(screen.getByTestId('rule-conflict-r-1').textContent).toContain('ترحيب ثانٍ')
    cleanup()
    renderWithProviders(<RuleRow rule={{ ...rule, is_enabled: false, conflicts }} {...props} />)
    expect(screen.queryByTestId('rule-conflict-r-1')).toBeNull()
  })

  it('draws the why box, the arrow and the decision box in the rule state', () => {
    renderWithProviders(<RuleRow rule={rule} {...props} />)
    expect(screen.getByTestId('rule-why-r-1')).toBeTruthy()
    expect(screen.getByTestId('rule-does-r-1')).toBeTruthy()
    expect(screen.getByTestId('rule-row-r-1').getAttribute('data-state')).toBe('ok')
  })

  it('hands the toggle to the board, which decides whether it passes through the dry-run sheet', async () => {
    const onToggle = vi.fn()
    renderWithProviders(<RuleRow rule={{ ...rule, is_enabled: false }} {...props} onToggle={onToggle} />)
    await userEvent.click(screen.getByTestId('toggle-r-1'))
    expect(onToggle).toHaveBeenCalledTimes(1)
  })
})

describe('LiveMatch', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    previewMatchNow.mockReset()
  })

  it('counts what the server counts, and keeps a dash when the draft is refused', async () => {
    previewMatchNow.mockResolvedValueOnce({ count: 7, scanned: 40, capped: false, examples: [{ id: 'a', full_name: 'سعد', status: 'new' }] })
    renderWithProviders(<LiveMatch conditions={[{ field: 'temperature', operator: 'equals', value: 'hot' }]} match="all" />)
    await waitFor(() => expect(screen.getByTestId('live-match-count').textContent).toBe('7'))

    previewMatchNow.mockRejectedValueOnce(new Error('422'))
    renderWithProviders(<LiveMatch conditions={[{ field: 'bad', operator: 'equals', value: '' }]} match="all" testId="second" />)
    await waitFor(() => expect(previewMatchNow).toHaveBeenCalledTimes(2))
    expect(screen.getByTestId('second-count').textContent).toBe('—')
  })
})
