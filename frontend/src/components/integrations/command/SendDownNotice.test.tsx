import { beforeEach, describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ReceiveNotice, SendDownNotice, SyncNotice } from '@/components/integrations/command/SendDownNotice'

describe('SendDownNotice', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('names the cause, the count, whose move it is and what is stopped', () => {
    renderWithProviders(<SendDownNotice down={{ group: 'mail_credentials', actor: 'owner', failures: 4, since: null, holds: { rules: 2, campaigns: 1 } }} />)

    expect(screen.getByTestId('send-down-reason')).toHaveTextContent('البريد يرفض الدخول')
    expect(screen.getByTestId('send-down')).toHaveTextContent('4')
    expect(screen.getByTestId('send-down-holds')).toHaveTextContent('2')
    expect(screen.getByTestId('send-down-actor')).toHaveTextContent('مالك المنصة')
  })

  it('shows no pill for nothing stopped or for a failure nobody owns', () => {
    renderWithProviders(<SendDownNotice down={{ group: 'unknown_group', actor: 'none', failures: 2, since: null, holds: { rules: 0, campaigns: 0 } }} />)

    expect(screen.getByTestId('send-down-reason')).toHaveTextContent('القناة ما تُرسل')
    expect(screen.queryByTestId('send-down-holds')).toBeNull()
    expect(screen.queryByTestId('send-down-actor')).toBeNull()
  })
})

describe('SyncNotice and ReceiveNotice', () => {
  it('names the late read, the last success and whose move it is', () => {
    renderWithProviders(<SyncNotice sync={{ last_success_at: '2026-12-25T09:00:00Z', last_attempt_at: null, reason: 'read_late', actor: 'owner', unresolved_rows: 3, consecutive_failures: 0 }} />)

    expect(screen.getByTestId('sync-reason')).toHaveTextContent('القراءة متأخرة')
    expect(screen.getByTestId('sync-last')).toHaveTextContent('آخر قراءة ناجحة')
    expect(screen.getByTestId('sync-rows')).toHaveTextContent('3')
    expect(screen.getByTestId('sync-actor')).toHaveTextContent('مالك المنصة')
  })

  it('says plainly when no read ever succeeded and when replies cannot come back', () => {
    renderWithProviders(<><SyncNotice sync={{ last_success_at: null, last_attempt_at: null, reason: 'read_failed', actor: 'admin', unresolved_rows: 0, consecutive_failures: 2 }} /><ReceiveNotice /></>)

    expect(screen.getByTestId('sync-last')).toHaveTextContent('ما نجحت')
    expect(screen.getByTestId('receive-notice')).toHaveTextContent('ما ترجع')
  })
})
