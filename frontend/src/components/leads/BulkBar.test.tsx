import { describe, expect, it, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { BulkBar } from './BulkBar'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', () => ({
  bulkLeads: vi.fn(),
  fetchLostReasons: vi.fn().mockResolvedValue([{ id: 'r-1', label: 'الميزانية', is_active: true }]),
}))

vi.mock('@/features/qualification', async (original) => ({
  ...(await original<typeof import('@/features/qualification')>()),
  bulkDecideQualification: vi.fn().mockResolvedValue({ updated: 2, skipped: 0 }),
}))

const { bulkLeads } = await import('@/features/leads')
const { bulkDecideQualification } = await import('@/features/qualification')

const done = { action: 'status', requested: 2, done: 2, done_ids: ['a', 'b'], skipped: [] }

describe('BulkBar', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.mocked(bulkLeads).mockReset()
  })

  it('will not lose leads without a reason', async () => {
    vi.mocked(bulkLeads).mockResolvedValue(done as never)
    const user = userEvent.setup()
    renderWithProviders(<BulkBar ids={['a', 'b']} people={[]} canAssign canDelete onClear={vi.fn()} />)

    await user.click(screen.getByTestId('bulk-status'))
    await user.click(screen.getByTestId('bulk-stage-lost'))
    expect(screen.getByTestId('bulk-apply')).toBeDisabled()

    await user.click(await screen.findByTestId('bulk-lost-reason-r-1'))
    await user.click(screen.getByTestId('bulk-apply'))

    await waitFor(() => expect(bulkLeads).toHaveBeenCalled())
    expect(vi.mocked(bulkLeads).mock.calls[0][0]).toMatchObject({ action: 'status', status: 'lost', lost_reason_id: 'r-1', ids: ['a', 'b'] })
  })

  it('sends delete only with confirmation, and hides it from people who may not delete', async () => {
    vi.mocked(bulkLeads).mockResolvedValue({ ...done, action: 'delete' } as never)
    const onClear = vi.fn()
    const user = userEvent.setup()
    const { unmount } = renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign canDelete onClear={onClear} />)

    await user.click(screen.getByTestId('bulk-delete'))
    expect(bulkLeads).not.toHaveBeenCalled()
    await user.click(screen.getByTestId('bulk-apply'))

    await waitFor(() => expect(bulkLeads).toHaveBeenCalledWith({ action: 'delete', ids: ['a'], confirm: true }))
    await waitFor(() => expect(onClear).toHaveBeenCalled())
    unmount()

    renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign={false} canDelete={false} onClear={vi.fn()} />)
    expect(screen.queryByTestId('bulk-delete')).toBeNull()
    expect(screen.queryByTestId('bulk-assign')).toBeNull()
  })

  it('assigns to a named person or to nobody', async () => {
    vi.mocked(bulkLeads).mockResolvedValue({ ...done, action: 'assign' } as never)
    const user = userEvent.setup()
    renderWithProviders(<BulkBar ids={['a']} people={[{ id: 'u-9', name: 'مندوب' }]} canAssign canDelete={false} onClear={vi.fn()} />)

    await user.click(screen.getByTestId('bulk-assign'))
    await user.click(screen.getByTestId('bulk-assignee-none'))
    await user.click(screen.getByTestId('bulk-apply'))

    await waitFor(() => expect(bulkLeads).toHaveBeenCalledWith({ action: 'assign', ids: ['a'], assigned_to: null }))
  })

  it('qualifies the ticked leads in one tap, and asks for a reason before saying not qualified', async () => {
    const onClear = vi.fn()
    const user = userEvent.setup()
    renderWithProviders(<BulkBar ids={['a', 'b']} people={[]} canAssign canDelete onClear={onClear} />)

    await user.click(screen.getByTestId('bulk-qualify'))
    await user.click(await screen.findByTestId('bulk-qualify-chips-no'))
    expect(bulkDecideQualification).not.toHaveBeenCalled()
    await user.click(screen.getByTestId('bulk-qualify-chips-reason-not_a_buyer'))

    await waitFor(() => expect(bulkDecideQualification).toHaveBeenCalledWith(['a', 'b'], { decision: 'not_qualified', reason: 'not_a_buyer' }))
    await waitFor(() => expect(onClear).toHaveBeenCalled())
  })
})
