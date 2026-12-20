import { describe, expect, it, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { ReportRow } from '@/types/api'
import { LostReasonsChart } from './LostReasonsChart'

const row = (key: string, label: string, total: number, share: number): ReportRow =>
  ({ key, label, total, qualified: 0, appointments: 0, won: 0, lost: total, conversion_rate: 0, share })

describe('LostReasonsChart', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('ranks the reasons by count on the shared ring board and leaves out a reason nobody lost for', () => {
    renderWithProviders(<LostReasonsChart rows={[row('price', 'السعر', 3, 30), row('budget', 'الميزانية', 7, 70), row('none', 'لا شيء', 0, 0)]} />)

    expect(screen.getByTestId('lost-reasons')).toBeInTheDocument()
    expect(screen.getByTestId('lost-reasons-board')).toBeInTheDocument()
    const items = screen.getAllByTestId(/^ranked-row-/)
    expect(items).toHaveLength(2)
    expect(items[0]).toHaveTextContent('الميزانية')
    expect(screen.queryByText('لا شيء')).not.toBeInTheDocument()
  })

  it('clips a very long reason and keeps the full text on hover, never stretching the row', () => {
    const long = 'سبب طويل جدًا '.repeat(20).trim()
    renderWithProviders(<LostReasonsChart rows={[row('long', long, 4, 100)]} />)

    const label = screen.getByTitle(long)
    expect(label.querySelector('.truncate')).not.toBeNull()
  })

  it('opens the lost leads the numbers are counted from', () => {
    renderWithProviders(<LostReasonsChart rows={[row('price', 'السعر', 2, 100)]} />)

    expect(screen.getByTestId('lost-reasons-open')).toHaveAttribute('href', '/leads?status[]=lost')
  })
})
