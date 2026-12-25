import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { TeamDecisions } from './TeamDecisions'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

vi.mock('@/features/myDay', () => ({ fetchTeamHealth: vi.fn(), closeAutomatedFollowUps: vi.fn(), reassignIdleLeads: vi.fn() }))
vi.mock('@/features/qualification', () => ({ fetchQualificationRules: vi.fn(), saveQualificationRules: vi.fn(), runQualificationRules: vi.fn() }))

const { fetchTeamHealth, closeAutomatedFollowUps, reassignIdleLeads } = await import('@/features/myDay')
const { fetchQualificationRules, saveQualificationRules, runQualificationRules } = await import('@/features/qualification')

const health = {
  late_follow_ups: { total: 1603, automated: 1603, oldest_days: 62, worst_rep: { id: 'r1', name: 'مندوب', late: 900 }, by_rep: [] },
  idle_reps: { reps: [{ id: 'g1', name: 'مندوب غائب', open: 347 }], open_leads: 347, rep_count: 1, candidates: [{ id: 'c1', name: 'مندوب نشط' }] },
  qualification: { open: 1618, unassessed: 1618, qualified: 0 },
  can_change_rules: true,
}

describe('team decisions', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view'] } as unknown as User })
    vi.mocked(fetchTeamHealth).mockResolvedValue(health as never)
    vi.mocked(fetchQualificationRules).mockResolvedValue({ is_enabled: false } as never)
    vi.mocked(runQualificationRules).mockResolvedValue({ dry_run: true, scanned: 1618, changed: 400, skipped: 0, by_status: {}, samples: [] } as never)
  })

  it('says what the server counted, with the worst rep, and asks before closing', async () => {
    vi.mocked(closeAutomatedFollowUps).mockResolvedValue({ closed: 1603, remaining: 0 })
    renderWithProviders(<TeamDecisions />)
    const card = await screen.findByTestId('decision-stale')
    expect(card.textContent).toContain('1,603')
    expect(card.textContent).toContain('مندوب')
    await userEvent.click(screen.getByTestId('decide-stale'))
    expect(closeAutomatedFollowUps).not.toHaveBeenCalled()
    await userEvent.click(screen.getByTestId('decide-approve'))
    await waitFor(() => expect(closeAutomatedFollowUps).toHaveBeenCalledWith(30))
  })

  it('hands the leads of a rep who never signed in to the chosen colleague only after approval', async () => {
    vi.mocked(reassignIdleLeads).mockResolvedValue({ moved: 347, skipped: 0, remaining: 0 })
    renderWithProviders(<TeamDecisions />)
    await userEvent.click(await screen.findByTestId('decide-idle'))
    expect(screen.getByTestId('decide-approve')).toBeDisabled()
    await userEvent.click(within(screen.getByTestId('decide-dialog')).getByTestId('decide-to-c1'))
    await userEvent.click(screen.getByTestId('decide-approve'))
    await waitFor(() => expect(reassignIdleLeads).toHaveBeenCalledWith('c1'))
  })

  it('turns the stopped qualification rules on with a preview first, never silently', async () => {
    vi.mocked(saveQualificationRules).mockResolvedValue({} as never)
    vi.mocked(runQualificationRules).mockResolvedValue({ dry_run: false, scanned: 1618, changed: 400, skipped: 0, by_status: {}, samples: [] } as never)
    renderWithProviders(<TeamDecisions />)
    await userEvent.click(await screen.findByTestId('decide-rules'))
    await waitFor(() => expect(screen.getByTestId('decide-dialog').textContent).toContain('400'))
    expect(saveQualificationRules).not.toHaveBeenCalled()
    await userEvent.click(screen.getByTestId('decide-approve'))
    await waitFor(() => expect(saveQualificationRules).toHaveBeenCalledWith({ is_enabled: true }))
  })

  it('draws nothing for a rep or for a team with nothing to decide', async () => {
    useAuth.setState({ user: { id: 'u', role: 'sales', permissions: [] } as unknown as User })
    const { container } = renderWithProviders(<TeamDecisions />)
    expect(container.innerHTML).toBe('')
    expect(fetchTeamHealth).not.toHaveBeenCalled()
  })
})
