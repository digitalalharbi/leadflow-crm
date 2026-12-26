import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { StaleJobsPanel } from './StaleJobsPanel'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const REPORT = { report: { queue: 'default', sampled: 3, waiting: 27, classes: [
  { job: 'SendQueuedEmail', count: 20, oldest_age_seconds: 39 * 86400, max_attempts: 3, kind: 'sender', decision: null },
  { job: 'SyncSheetRows', count: 7, oldest_age_seconds: 39 * 86400, max_attempts: 0, kind: 'safe', decision: 'keep' },
] } }

describe('the stale jobs panel', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => vi.restoreAllMocks())

  it('names a sender class as one and records the owner decision without deleting anything', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(REPORT)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({})
    renderWithProviders(<StaleJobsPanel queue="default" />)

    expect(await screen.findByTestId('stale-class-SendQueuedEmail')).toHaveAttribute('data-tone', 'warn')
    expect(screen.getByTestId('stale-class-SyncSheetRows')).toHaveAttribute('data-tone', 'good')

    fireEvent.click(screen.getByTestId('stale-later-SendQueuedEmail'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/super-admin/queue-health/default/stale/decision', { job: 'SendQueuedEmail', decision: 'review_later', confirm: true }))
    expect(post).toHaveBeenCalledTimes(1)
  })

  it('shows nothing when the queue could not be read', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ report: null })
    const { container } = renderWithProviders(<StaleJobsPanel queue="default" />)

    await waitFor(() => expect(container.querySelector('[data-testid^="stale-"]')).toBeNull())
  })
})
