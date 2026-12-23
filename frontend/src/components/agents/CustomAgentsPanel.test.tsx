import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { useAuth } from '@/stores/auth'
import { CustomAgentsPanel } from './CustomAgentsPanel'
import type { CustomAgent, CustomAgentRun } from '@/features/customAgents'
import type { Proposal } from '@/features/proposals'

const proposal = (with_: Partial<Proposal> = {}): Proposal => ({
  id: 'p1', action: 'pause', platform: 'meta', status: 'pending', payload: {}, reason: 'صرف بلا عملاء مؤهلين', expected_impact: null, proposed_by: 'agent', agent: 'campaign',
  proposer: null, decider: null, decided_at: null, decision_note: null, approval: 'manual', policy: { allowed: true, blocks: [], warnings: [], limits: {} }, error: null,
  executed_at: null, created_at: null, campaign: { id: 'c1', name: 'حملة تصرف', daily_budget_minor: 10000 }, ad_set: null, ad: null, ...with_,
})

const agent = (with_: Partial<CustomAgent> = {}): CustomAgent => ({
  id: 'a1', name: 'مراقب الحملات', role: 'راقب الحملات وبلّغني', tools: ['analyze_campaigns'], trigger: 'manual', trigger_config: null, mode: 'recommend',
  is_paused: false, last_run_at: null, last_outcome: null, runs_today: 0, retry_at: null, ...with_,
})

const run = (with_: Partial<CustomAgentRun> = {}): CustomAgentRun => ({
  id: 'r1', trigger: 'manual', outcome: 'ok', reason: null, mode: 'recommend', engine: 'rules', findings: 3, proposals: 1, tools: ['analyze_campaigns'], note: null, at: '2026-12-23T06:00:00Z', items: [], ...with_,
})

function mount(agents: CustomAgent[], runs: CustomAgentRun[], role = 'admin') {
  useAuth.setState({ user: { id: 1, role } as never })
  vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
    if (url.endsWith('/runs')) return { runs } as never

    return { agents, tools: ['get_performance', 'analyze_campaigns'], conditions: ['bad_finding'], limits: { agents: 5, daily_runs: 6 } } as never
  })
  render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><CustomAgentsPanel /></QueryClientProvider>)
}

describe('CustomAgentsPanel', () => {
  beforeEach(async () => {
    vi.restoreAllMocks()
    await i18n.changeLanguage('en')
  })

  it('shows each agent with its run log and the outcome of every run', async () => {
    mount([agent()], [run(), run({ id: 'r2', outcome: 'skipped', reason: 'daily_cap', findings: 0, proposals: 0 })])

    expect(await screen.findByTestId('custom-agent-log')).toBeInTheDocument()
    const rows = await screen.findAllByTestId('custom-agent-run-row')
    expect(rows.map((r) => r.getAttribute('data-outcome'))).toEqual(['ok', 'skipped'])
    expect(rows[0]).toHaveTextContent('3 findings')
    expect(rows[1]).toHaveTextContent("Reached today's run limit.")
  })

  it('pauses an agent through the server and runs it by hand', async () => {
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ agent: agent({ is_paused: true }), run: run() } as never)
    mount([agent()], [])

    fireEvent.click(await screen.findByTestId('custom-agent-pause'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/agents/custom/a1/pause'))
    fireEvent.click(screen.getByTestId('custom-agent-run'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/agents/custom/a1/run'))
  })

  it('offers only the server whitelist and will not save an automatic agent without the analysis tool', async () => {
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ agent: agent() } as never)
    mount([], [])

    fireEvent.click((await screen.findAllByRole('button', { name: 'New agent' }))[0])
    fireEvent.change(screen.getByTestId('custom-agent-name'), { target: { value: 'وكيل' } })
    fireEvent.change(screen.getByTestId('custom-agent-role'), { target: { value: 'راقب الصرف وبلّغني بأي قفزة' } })
    expect(screen.queryByTestId('custom-tool-propose_action')).toBeNull()

    fireEvent.click(screen.getByTestId('custom-tool-analyze_campaigns')) // off
    fireEvent.click(screen.getByTestId('custom-tool-get_performance')) // on
    fireEvent.click(screen.getByTestId('custom-mode-auto'))
    expect(screen.getByTestId('custom-auto-needs')).toBeInTheDocument()
    expect(screen.getByTestId('custom-agent-save')).toBeDisabled()

    fireEvent.click(screen.getByTestId('custom-tool-analyze_campaigns'))
    fireEvent.click(screen.getByTestId('custom-agent-save'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/agents/custom', expect.objectContaining({ mode: 'auto', tools: ['get_performance', 'analyze_campaigns'] })))
  })

  it('is read only for someone who is not an administrator', async () => {
    mount([agent()], [], 'manager')

    expect(await screen.findByTestId('custom-agent-log')).toBeInTheDocument()
    expect(screen.queryByTestId('custom-agent-new')).toBeNull()
    expect(screen.queryByTestId('custom-agent-pause')).toBeNull()
  })

  it('decides what a run filed from the log, through the approval inbox endpoints', async () => {
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ proposal: proposal({ status: 'rejected' }) } as never)
    mount([agent({ mode: 'auto' })], [run({ proposals: 1, items: [proposal()] })])

    const row = await screen.findByTestId('run-proposal')
    expect(row).toHaveTextContent('حملة تصرف')
    fireEvent.click(screen.getByTestId('run-proposal-reject'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/action-proposals/p1/reject'))
    await waitFor(() => expect(screen.getByTestId('run-proposal')).toHaveAttribute('data-status', 'rejected'))
    expect(screen.queryByTestId('run-proposal-approve')).toBeNull()
  })

  it('offers no decision to someone the server gave no rows, and says how many wait', async () => {
    mount([agent({ mode: 'auto' })], [run({ proposals: 2, items: [] })], 'manager')

    expect(await screen.findByTestId('custom-agent-no-rights')).toHaveTextContent('2')
    expect(screen.queryByTestId('run-proposal-approve')).toBeNull()
  })

  it('shows a failed run as what happened then what is needed, with the retry clock or a retry button', async () => {
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ run: run() } as never)
    mount([agent({ retry_at: '2026-12-23T07:00:00Z' })], [run({ outcome: 'failed', note: 'provider down', findings: 0, proposals: 0 })])

    expect(await screen.findByTestId('custom-agent-failed')).toHaveTextContent('provider down')
    expect(screen.getByTestId('custom-agent-retry-at')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('custom-agent-retry'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/agents/custom/a1/run'))
  })

  it('says it needs a person when no retry is left', async () => {
    mount([agent()], [run({ outcome: 'failed', note: 'x', findings: 0, proposals: 0 })], 'manager')

    expect(await screen.findByTestId('custom-agent-failed')).toBeInTheDocument()
    expect(screen.queryByTestId('custom-agent-retry-at')).toBeNull()
    expect(screen.queryByTestId('custom-agent-retry')).toBeNull()
  })
})
