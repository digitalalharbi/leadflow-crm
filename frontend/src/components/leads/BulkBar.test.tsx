import { describe, expect, it, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { BulkBar } from './BulkBar'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', () => ({
  bulkLeads: vi.fn(),
  bulkLeadsByFilter: vi.fn(),
  fetchBulkOperation: vi.fn(),
  previewBulk: vi.fn().mockResolvedValue({ requested: 2, would_change: 1, would_skip: { unchanged: 1 } }),
  fetchLostReasons: vi.fn().mockResolvedValue([{ id: 'r-1', label: 'الميزانية', is_active: true }]),
}))

vi.mock('@/features/qualification', async (original) => ({
  ...(await original<typeof import('@/features/qualification')>()),
  bulkDecideQualification: vi.fn().mockResolvedValue({ updated: 2, skipped: 0 }),
}))

const { bulkLeads, bulkLeadsByFilter, fetchBulkOperation } = await import('@/features/leads')
const { bulkDecideQualification } = await import('@/features/qualification')

const done = { action: 'status', requested: 2, done: 2, done_ids: ['a', 'b'], skipped: [] }

describe('BulkBar', () => {
  it('says how many leads would change before the press, and applies nothing for that', async () => {
    const user = userEvent.setup()
    renderWithProviders(<BulkBar ids={['a', 'b']} people={[]} canAssign canDelete onClear={vi.fn()} />)

    await user.click(screen.getByTestId('bulk-status'))
    await user.click(screen.getByTestId('bulk-stage-contacted'))

    expect(await screen.findByTestId('bulk-preview')).toHaveTextContent('1')
    expect(bulkLeads).not.toHaveBeenCalled()
  })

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
  }, 30_000)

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

  it('offers every match beyond the page, and refuses it past the ceiling', async () => {
    const onSelect = vi.fn()
    const user = userEvent.setup()
    const { unmount } = renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign canDelete onClear={vi.fn()} selectAll={{ total: 340, max: 5000, onSelect }} />)

    await user.click(screen.getByTestId('bulk-select-all'))
    expect(onSelect).toHaveBeenCalled()
    unmount()

    renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign canDelete onClear={vi.fn()} selectAll={{ total: 9000, max: 5000, onSelect }} />)
    expect(screen.getByTestId('bulk-select-all')).toBeDisabled()
  })

  it('applies to every match through the filters, shows progress and clears when it is done', async () => {
    vi.mocked(bulkLeadsByFilter).mockResolvedValue({ operation: { id: 'op-1', action: 'temperature', status: 'queued', total: 340, processed: 0, done: 0, skipped: {}, error: null, finished_at: null } })
    vi.mocked(fetchBulkOperation)
      .mockResolvedValueOnce({ operation: { id: 'op-1', action: 'temperature', status: 'running', total: 340, processed: 100, done: 100, skipped: {}, error: null, finished_at: null } })
      .mockResolvedValue({ operation: { id: 'op-1', action: 'temperature', status: 'done', total: 340, processed: 340, done: 340, skipped: {}, error: null, finished_at: '2026-12-23T10:00:00Z' } })
    const onClear = vi.fn()
    const user = userEvent.setup()
    renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign canDelete onClear={onClear} scope={{ filters: { status: ['new'] }, total: 340 }} />)

    expect(screen.getByTestId('bulk-count')).toHaveTextContent('340')
    await user.click(screen.getByTestId('bulk-temperature'))
    await user.click(screen.getByTestId('bulk-temperature-hot'))
    await user.click(screen.getByTestId('bulk-apply'))

    await waitFor(() => expect(bulkLeadsByFilter).toHaveBeenCalledWith({ action: 'temperature', temperature: 'hot', filters: { status: ['new'] } }))
    expect(bulkLeads).not.toHaveBeenCalled()
    expect(await screen.findByTestId('bulk-progress')).toBeInTheDocument()
    await waitFor(() => expect(onClear).toHaveBeenCalled(), { timeout: 5000 })
  })

  it('shows the export only to people who may export', () => {
    const { unmount } = renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign canDelete canExport onClear={vi.fn()} />)
    expect(screen.getByTestId('bulk-export')).toBeInTheDocument()
    unmount()

    renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign canDelete onClear={vi.fn()} />)
    expect(screen.queryByTestId('bulk-export')).toBeNull()
  })

  it('does not offer qualifying for every match: it decides lead by lead', () => {
    renderWithProviders(<BulkBar ids={['a']} people={[]} canAssign canDelete onClear={vi.fn()} scope={{ filters: {}, total: 340 }} />)
    expect(screen.queryByTestId('bulk-qualify')).toBeNull()
  })
})
