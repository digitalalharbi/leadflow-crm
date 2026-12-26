import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { HistoryImportPanel } from '@/components/integrations/command/HistoryImportPanel'

const post = vi.fn()
vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), apiPost: (u: string, b: unknown) => post(u, b) }))

const report = { rows: 5, valid: 3, refused: 2, unique_customers: 2, already_known: 0, new_customers: 2, repeat_registrations: 1, refused_by_reason: { no_date: 1 }, first_at: null, last_at: null }

describe('HistoryImportPanel', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    post.mockReset()
    post.mockImplementation(async (url: string) => url.endsWith('dry-run') ? { report } : url.endsWith('rollback') ? { rolled_back_leads: 2 } : {})
  })

  it('cannot preview without the phone and the date column', () => {
    renderWithProviders(<HistoryImportPanel importId="i1" mapping={{ Phone: 'phone' }} />)

    expect(screen.getByTestId('history-preview')).toBeDisabled()
  })

  it('files nothing before a preview, then approves, then rolls back in a second step', async () => {
    renderWithProviders(<HistoryImportPanel importId="i1" mapping={{ Phone: 'phone', Date: 'received_at' }} />)

    expect(screen.queryByTestId('history-approve')).toBeNull()
    fireEvent.click(screen.getByTestId('history-preview'))
    await waitFor(() => expect(screen.getByTestId('history-valid')).toHaveTextContent('3'))
    expect(screen.getByTestId('history-customers')).toHaveTextContent('2')
    expect(post).not.toHaveBeenCalledWith('/imports/i1/history/approve', expect.anything())

    fireEvent.click(screen.getByTestId('history-approve'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/imports/i1/history/approve', {}))

    fireEvent.click(await screen.findByTestId('history-rollback'))
    expect(post).not.toHaveBeenCalledWith('/imports/i1/history/rollback', expect.anything())
    fireEvent.click(await screen.findByTestId('history-rollback-confirm'))
    await waitFor(() => expect(screen.getByTestId('history-rolled-back')).toBeInTheDocument())
  })
})
