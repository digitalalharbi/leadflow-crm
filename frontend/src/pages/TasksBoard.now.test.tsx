import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { TasksBoardPage } from './TasksBoard'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'

const board = (summary: unknown) => ({
  counts: { overdue: 1643, today: 2, upcoming: 5 }, more: { overdue: true, today: false, upcoming: false }, items: [], load: null, summary,
})

describe('what the tasks board says before the first card', () => {
  beforeEach(() => vi.restoreAllMocks())

  it('shows the server figures, counted over everything, and opens the late lane in one press', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(board({ oldest_overdue_hours: 96, hot_overdue: 37, done_7d: 120, on_time_pct: 64 }) as never)
    renderWithProviders(<TasksBoardPage />)

    expect(await screen.findByTestId('now-hot-value')).toHaveTextContent('37')
    expect(screen.getByTestId('now-done-value')).toHaveTextContent('120')
    expect(screen.getByTestId('now-ontime-value')).toHaveTextContent('64%')
    expect(screen.getByTestId('now-oldest')).toHaveAttribute('data-tone', 'bad')
    fireEvent.click(screen.getAllByTestId('now-open-late')[0])
    expect(screen.getByTestId('lane-overdue').className).not.toContain('hidden')
  })

  it('keeps what nobody could measure as a dash, and an older server answer without a summary draws no strip', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValueOnce(board({ oldest_overdue_hours: null, hot_overdue: 0, done_7d: 0, on_time_pct: null }) as never)
    const { unmount } = renderWithProviders(<TasksBoardPage />)
    expect(await screen.findByTestId('now-ontime-value')).toHaveTextContent('—')
    expect(screen.getByTestId('now-oldest-value')).toHaveTextContent('—')
    expect(screen.queryByTestId('now-open-late')).toBeNull()
    unmount()

    vi.spyOn(api, 'apiGet').mockResolvedValue(board(undefined) as never)
    renderWithProviders(<TasksBoardPage />)
    expect(await screen.findByTestId('task-board')).toBeInTheDocument()
    expect(screen.queryByTestId('now-strip')).toBeNull()
  })
})
