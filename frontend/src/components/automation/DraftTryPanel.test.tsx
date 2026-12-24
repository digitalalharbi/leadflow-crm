import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { DraftTryPanel } from './DraftTryPanel'

const post = vi.fn()
vi.mock('@/lib/api', async (original) => ({ ...(await original<typeof import('@/lib/api')>()), apiPost: (...args: unknown[]) => post(...args) }))

const board = { trigger: 'lead.created', conditions: [], actions: [{ type: 'add_tag', tag: 'x' }] }

describe('DraftTryPanel', () => {
  beforeEach(async () => {
    post.mockReset()
    await i18n.changeLanguage('en')
  })

  it('sends the draft with the pretend lead and shows the verdict', async () => {
    post.mockResolvedValue({ dry_run: { matched: true, branch: 'then', conditions: [], steps: [], lead: { id: null, name: 'عميل تجريبي', status: 'new' }, trigger: 'lead.created', mode: 'auto', match: 'all', cap: { cap: null, used: 0, left: null, reached: false }, lead_closed: false, sends_nothing: true, draft: true } })
    renderWithProviders(<DraftTryPanel board={board} payload={{ name: 'x', trigger: 'lead.created' }} />)

    fireEvent.click(screen.getByTestId('draft-try-run'))

    await waitFor(() => expect(screen.getByTestId('draft-try-verdict').getAttribute('data-matched')).toBe('true'))
    expect(post).toHaveBeenCalledWith('/automation/dry-run', expect.objectContaining({ trigger: 'lead.created', sample: expect.objectContaining({ platform: 'snapchat', has_phone: true }) }))
  })

  it('offers the outcome chips only for the outcome trigger', () => {
    const { rerender } = renderWithProviders(<DraftTryPanel board={board} payload={{}} />)
    expect(screen.queryByTestId('draft-outcome')).toBeNull()
    rerender(<DraftTryPanel board={{ ...board, trigger: 'lead.outcome_recorded' }} payload={{}} />)
    expect(screen.getByTestId('draft-outcome')).toBeTruthy()
  })
})
