import { describe, expect, it, vi, beforeAll, beforeEach } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { QueueBoard, classTone, queueTone, type QueueBoardData } from './QueueBoard'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const NOW = new Date().toISOString()

const DATA: QueueBoardData = {
  window_days: 7,
  connection: 'redis',
  worker_heartbeat_age_seconds: 40,
  totals: { failed_24h: 3, failed_window: 5, classes: 2 },
  queues: [
    { name: 'default', waiting: 12, delayed: 0, reserved: 1, oldest_age_seconds: 30, failed_24h: 3 },
    { name: 'heavy', waiting: null, delayed: null, reserved: null, oldest_age_seconds: null, failed_24h: 0 },
  ],
  classes: [
    { job: 'SendQueuedEmail', queue: 'default', count_24h: 3, count_window: 5, last_failed_at: NOW, reason: 'RuntimeException: SMTP refused', hourly: [...Array(23).fill(0), 3], recent: [{ failed_at: NOW, reason: 'RuntimeException: SMTP refused' }] },
    { job: 'SyncSheetSource', queue: 'heavy', count_24h: 0, count_window: 2, last_failed_at: new Date(Date.now() - 3 * 86_400_000).toISOString(), reason: 'grant revoked', hourly: Array(24).fill(0), recent: [] },
  ],
}

describe('the platform queue board', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('ar')
    Element.prototype.scrollTo = vi.fn()
  })
  beforeEach(() => vi.restoreAllMocks())

  it('shows depth as a dash, never a zero, when the queue could not be read', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(DATA)
    renderWithProviders(<QueueBoard />)

    expect(await screen.findByTestId('queue-waiting-heavy')).toHaveTextContent('—')
    expect(screen.getByTestId('queue-waiting-default')).toHaveTextContent('12')
  })

  it('marks a class that failed an hour ago as urgent and an old one as history', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(DATA)
    renderWithProviders(<QueueBoard />)

    const fresh = await screen.findByTestId('queue-class-SendQueuedEmail')
    expect(fresh.querySelector('[data-tone]')).toHaveAttribute('data-tone', 'danger')
    expect(screen.getByTestId('queue-class-SyncSheetSource').querySelector('[data-tone]')).toHaveAttribute('data-tone', 'muted')
  })

  it('opens a class to its recent reasons and filters by queue', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(DATA)
    renderWithProviders(<QueueBoard />)

    fireEvent.click(await screen.findByTestId('queue-class-SendQueuedEmail'))
    expect(await screen.findByTestId('queue-drill-SendQueuedEmail')).toHaveTextContent('SMTP refused')

    fireEvent.click(screen.getByTestId('queue-filter-heavy'))
    expect(screen.queryByTestId('queue-class-SendQueuedEmail')).toBeNull()
    expect(screen.getByTestId('queue-class-SyncSheetSource')).toBeInTheDocument()
  })

  it('retrying asks first, sends the confirm with the queue and class, and nothing goes before the owner agrees', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(DATA)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ retried: 3 })
    renderWithProviders(<QueueBoard />)

    fireEvent.click(await screen.findByTestId('queue-class-SendQueuedEmail'))
    fireEvent.click(await screen.findByTestId('queue-retry-SendQueuedEmail'))
    expect(await screen.findByTestId('queue-retry-confirm')).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: i18n.t('queueBoard.retryDone') }))
    await vi.waitFor(() => expect(post).toHaveBeenCalledWith('/super-admin/queue-health/retry', { queue: 'default', job: 'SendQueuedEmail', confirm: true }))
  })

  it('tones are read from age: a queue where the oldest job waited a quarter hour is a fault', () => {
    expect(queueTone({ name: 'q', waiting: 3, delayed: 0, reserved: 0, oldest_age_seconds: 1000, failed_24h: 0 })).toBe('danger')
    expect(queueTone({ name: 'q', waiting: null, delayed: null, reserved: null, oldest_age_seconds: null, failed_24h: 0 })).toBe('muted')
    expect(classTone({ count_24h: 1, last_failed_at: new Date(Date.now() - 5 * 3_600_000).toISOString() })).toBe('warning')
  })
})
