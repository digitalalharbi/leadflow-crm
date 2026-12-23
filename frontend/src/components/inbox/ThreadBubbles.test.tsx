import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { ThreadBubbles } from './ThreadBubbles'
import type { LeadMessage } from '@/types/api'

const failed = {
  id: 'm1', direction: 'outbound', channel: 'whatsapp', message_type: 'text', template_name: null, body: 'أهلًا', status: 'failed',
  sent_at: null, delivered_at: null, read_at: null, failed_at: null, failure_code: 'transport_error', failure_reason: 'timeout',
  failure: { group: 'provider_error', kind: 'delivery', actor: 'none' }, can_retry: true, created_at: '2026-12-23T10:00:00Z',
} as unknown as LeadMessage

describe('ThreadBubbles', () => {
  it('shows why a message failed and sends it again on one press', async () => {
    const onRetry = vi.fn()
    render(<MemoryRouter><ThreadBubbles messages={[failed]} onRetry={onRetry} /></MemoryRouter>)

    expect(screen.getByTestId('thread-failure')).toBeTruthy()
    await userEvent.click(screen.getByTestId('thread-retry'))
    expect(onRetry).toHaveBeenCalledWith(failed)
  })

  it('offers no retry where the server says there is none', () => {
    render(<MemoryRouter><ThreadBubbles messages={[{ ...failed, can_retry: false }]} onRetry={vi.fn()} /></MemoryRouter>)
    expect(screen.queryByTestId('thread-retry')).toBeNull()
  })
})
