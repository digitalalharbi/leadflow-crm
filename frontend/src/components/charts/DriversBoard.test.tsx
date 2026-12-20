import { beforeEach, describe, expect, it } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { DriversBoard } from './DriversBoard'

const rows = [
  { key: 'under_5m', leads: 40, won: 8, win_rate: 20 },
  { key: 'under_30m', leads: 10, won: 1, win_rate: 10 },
  { key: 'never', leads: 0, won: 0, win_rate: null },
]

describe('DriversBoard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('draws leads in the ring by default and keeps a band with no leads out of it', () => {
    renderWithProviders(<DriversBoard rows={rows} label={(k) => k} testId="d" />)
    expect(screen.getByTestId('ranked-arc-under_5m')).toBeInTheDocument()
    expect(screen.queryByTestId('ranked-arc-never')).toBeNull()
    expect(screen.getByTestId('ranked-total')).toHaveTextContent('50')
  })

  it('never adds win rates up, and shows a dash for a band that has none', () => {
    renderWithProviders(<DriversBoard rows={rows} label={(k) => k} testId="d" />)
    fireEvent.click(screen.getByTestId('ranked-metric-win_rate'))
    expect(screen.getByTestId('ranked-total')).toHaveTextContent('—')
    expect(screen.queryByTestId('ranked-arc-under_5m')).toBeNull()
    expect(screen.getByTestId('ranked-row-never')).toHaveTextContent('—')
    expect(screen.getByTestId('ranked-row-under_5m')).toHaveTextContent('20')
  })
})
