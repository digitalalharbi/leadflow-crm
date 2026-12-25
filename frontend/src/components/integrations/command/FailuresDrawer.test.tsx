import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { HubFailure } from '@/features/integrationHub'
import { FailuresDrawer } from './FailuresDrawer'

const f = (over: Partial<HubFailure>): HubFailure => ({ id: 'a', channel: 'meta', kind: 'pull', group: 'auth', reason: 'token expired', at: '2026-12-25T09:00:00Z', attempts: 2, count: 1, retryable: true, ...over })

function drawer(failures: HubFailure[], onRetry = vi.fn()) {
  renderWithProviders(
    <FailuresDrawer open channel="" channelNames={[{ key: 'meta', name: 'Meta' }, { key: 'tiktok', name: 'TikTok' }]} failures={failures} loading={false} error={false} pending={false}
      onChannel={vi.fn()} onClose={vi.fn()} onRetry={onRetry} />,
  )
}

describe('FailuresDrawer', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('names each failure by its category and filters by it with chips', () => {
    drawer([f({ id: 'a', category: 'credential' }), f({ id: 'b', channel: 'tiktok', category: 'timeout', group: 'network', reason: 'timed out' })])

    expect(screen.getByTestId('failure-a').getAttribute('data-category')).toBe('credential')
    expect(screen.getByTestId('failure-b').getAttribute('data-category')).toBe('timeout')

    fireEvent.click(screen.getByTestId('failures-group-timeout'))
    expect(screen.queryByTestId('failure-a')).toBeNull()
    expect(screen.getByTestId('failure-b')).toBeTruthy()
  })

  it('retries only what can be retried', () => {
    const onRetry = vi.fn()
    drawer([f({ id: 'a' }), f({ id: 'b', retryable: false })], onRetry)

    expect(screen.queryByTestId('retry-b')).toBeNull()
    fireEvent.click(screen.getByTestId('retry-all'))
    expect(onRetry).toHaveBeenCalledWith(['a'])
  })

  it('uses chips, never a select', () => {
    drawer([f({})])
    expect(document.querySelector('select')).toBeNull()
  })
})
