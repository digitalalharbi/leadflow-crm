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
