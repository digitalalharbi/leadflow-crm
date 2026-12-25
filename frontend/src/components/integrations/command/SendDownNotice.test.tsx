import { beforeEach, describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { SendDownNotice } from '@/components/integrations/command/SendDownNotice'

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
