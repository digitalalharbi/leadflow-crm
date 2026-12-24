import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ContactSequencePanel } from './ContactSequencePanel'

const get = vi.fn()
const put = vi.fn()
const post = vi.fn()
vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: (...args: unknown[]) => get(...args),
  apiPut: (...args: unknown[]) => put(...args),
  apiPost: (...args: unknown[]) => post(...args),
}))

const base = { id: 'x', is_enabled: false, first_due_minutes: 15, gaps: [180, 1440, 2880, 4320], max_attempts: 5, working_hours_only: true, missed_grace_minutes: 60, max_missed: 2, version: 1 }

describe('ContactSequencePanel', () => {
  beforeEach(async () => {
    get.mockReset(); put.mockReset(); post.mockReset()
    await i18n.changeLanguage('en')
    get.mockImplementation((url: string) => Promise.resolve(url.endsWith('/runs')
      ? { runs: [{ id: 'r1', status: 'failed', stop_reason: null, attempts: 2, missed: 0, next_due_at: null, last_error: 'boom', lead: { id: 'l1', name: 'Saad' } }] }
      : { sequence: base, stats: { active: 2, completed: 0, stopped: 1, exhausted: 0, failed: 1 } }))
    put.mockResolvedValue({ sequence: base })
    post.mockResolvedValue({ run: { id: 'r1', status: 'active' } })
  })

  it('saves a choice made on a chip and offers a retry only on a stuck run', async () => {
    renderWithProviders(<ContactSequencePanel />)

    fireEvent.click(await screen.findByTestId('sequence-enabled-on'))
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { is_enabled: true }))

    fireEvent.click(screen.getByTestId('sequence-pace-intensive'))
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { gaps: [60, 180, 720, 1440] }))

    fireEvent.click(await screen.findByTestId('sequence-retry'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/automation/sequence/runs/r1/retry', {}))
  })
})
