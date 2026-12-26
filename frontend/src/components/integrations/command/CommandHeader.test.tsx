import { beforeEach, describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { CommandHeader } from './CommandHeader'

const summary = { total: 6, connected: 2, receiving: 2, readiness: 100, lastSuccessAt: null as string | null, received: 492, failed: 0, unmapped: 0, attention: 0, waitingOwner: 0 }

describe('CommandHeader', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows the clock alone for a success today, so a narrow cell never clips it', () => {
    const at = new Date(); at.setHours(9, 5, 0, 0)
    renderWithProviders(<CommandHeader summary={{ ...summary, lastSuccessAt: at.toISOString() }} days={30} onOpen={() => {}} />)

    expect(screen.getByTestId('metric-last').textContent).toContain('09:05')
    expect(screen.getByTestId('metric-last').textContent).not.toContain('اليوم')
  })

  it('keeps the labels short enough for a phone and says nothing it does not know', () => {
    renderWithProviders(<CommandHeader summary={summary} days={30} onOpen={() => {}} />)

    expect(screen.getByTestId('metric-connected').textContent).toContain('المتصلة')
    expect(screen.getByTestId('metric-last').textContent).toContain('—')
  })
})
