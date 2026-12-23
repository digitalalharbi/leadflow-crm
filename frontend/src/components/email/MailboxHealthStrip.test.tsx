import { beforeAll, describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { MailboxHealthStrip, syncTone } from './MailboxHealthStrip'
import type { MailboxHealth } from '@/features/mailbox'

const NOW = new Date('2026-12-23T12:00:00Z').getTime()

const health = (over: Partial<MailboxHealth> = {}): MailboxHealth => ({
  token_expires_at: null, renewable: true, last_synced_at: null, next_attempt_at: null, failures: 0,
  replies_today: 0, bounces_today: 0, sends_today: 0, ...over,
})

describe('the mailbox health strip', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('reads a mailbox never read as a dash, not as a good one', () => {
    render(<MailboxHealthStrip health={health()} reconnect={false} lang="ar" />)

    expect(screen.getByTestId('mailbox-health-sync')).toHaveAttribute('data-tone', 'idle')
    expect(screen.getByTestId('mailbox-health-sync')).toHaveTextContent('—')
    expect(screen.getByTestId('mailbox-health-token')).toHaveTextContent('—')
  })

  it('an expired access token on a grant that renews is calm, a dead grant is not', () => {
    const expired = health({ token_expires_at: new Date(Date.now() - 60_000).toISOString() })
    const { unmount } = render(<MailboxHealthStrip health={expired} reconnect={false} lang="ar" />)
    expect(screen.getByTestId('mailbox-health-token')).toHaveTextContent('يتجدد تلقائيًا')
    expect(screen.getByTestId('mailbox-health-token')).toHaveAttribute('data-tone', 'warn')
    unmount()

    render(<MailboxHealthStrip health={expired} reconnect lang="ar" />)
    expect(screen.getByTestId('mailbox-health-token')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('mailbox-health-token')).toHaveTextContent('انتهت')
  })

  it('shows the minutes left, the replies read today, and bounces only when there are some', () => {
    const soon = health({ token_expires_at: new Date(Date.now() + 41 * 60_000).toISOString(), replies_today: 3 })
    const { unmount } = render(<MailboxHealthStrip health={soon} reconnect={false} lang="ar" />)
    expect(screen.getByTestId('mailbox-health-token')).toHaveTextContent('41')
    expect(screen.getByTestId('mailbox-health-replies')).toHaveTextContent('3')
    expect(screen.queryByTestId('mailbox-health-bounces')).toBeNull()
    unmount()

    render(<MailboxHealthStrip health={health({ bounces_today: 2 })} reconnect={false} lang="ar" />)
    expect(screen.getByTestId('mailbox-health-bounces')).toHaveTextContent('2')
  })

  it('judges how fresh the last read is, and a backing-off mailbox is a problem', () => {
    const ago = (minutes: number) => new Date(NOW - minutes * 60_000).toISOString()

    expect(syncTone(health({ last_synced_at: ago(4) }), NOW)).toBe('good')
    expect(syncTone(health({ last_synced_at: ago(40) }), NOW)).toBe('warn')
    expect(syncTone(health({ last_synced_at: ago(300) }), NOW)).toBe('bad')
    expect(syncTone(health({ last_synced_at: ago(1), failures: 2, next_attempt_at: ago(-5) }), NOW)).toBe('bad')
  })
})
