import { beforeEach, describe, expect, it } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { CampaignQualityRow } from '@/types/api'
import { PlatformsBoard } from './PlatformsBoard'

const row = (platform: string, leads: number, won: number): CampaignQualityRow =>
  ({ platform, leads, qualified: 0, appointments: 0, won }) as unknown as CampaignQualityRow

describe('PlatformsBoard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('sums a platform across its campaigns and ranks by leads', () => {
    renderWithProviders(<PlatformsBoard rows={[row('meta', 10, 1), row('meta', 15, 0), row('snapchat', 5, 2)]} />)
    expect(screen.getByTestId('ranked-total')).toHaveTextContent('30')
    expect(screen.getByTestId('ranked-row-meta')).toHaveTextContent('25')
    expect(screen.getByTestId('ranked-row-snapchat')).toHaveTextContent('5')
  })

  it('switches the measure with the chips', () => {
    renderWithProviders(<PlatformsBoard rows={[row('meta', 25, 1), row('snapchat', 5, 2)]} />)
    fireEvent.click(screen.getByTestId('ranked-metric-won'))
    expect(screen.getByTestId('ranked-total')).toHaveTextContent('3')
  })
})
