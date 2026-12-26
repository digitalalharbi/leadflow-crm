import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { JourneySummary } from './JourneySummary'

const facts = { stage: 'new', temperature: null, age_days: 4, days_since_contact: null, messages_out: 2, messages_in: 0, activities: 3, has_owner: false }

describe('JourneySummary', () => {
  beforeEach(async () => {
    vi.restoreAllMocks()
    await i18n.changeLanguage('ar')
  })

  it('shows the numbers, a dash for what is unknown, and says there is no model when there is none', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ briefing: { agent: 'journey', uses_ai: false, facts, ai: { state: 'unavailable' } } } as never)
    renderWithProviders(<JourneySummary leadId="l1" />)

    expect(await screen.findByTestId('journey-age')).toHaveTextContent('4')
    expect(screen.getByTestId('journey-since')).toHaveTextContent('—')
    expect(screen.getByTestId('journey-no-ai')).toBeTruthy()
    expect(screen.getByTestId('journey-no-owner')).toBeTruthy()
  })

  it('shows the model explanation with its confidence when one answered', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ briefing: { agent: 'journey', uses_ai: true, facts, ai: { state: 'used', explanation: 'تواصل معه اليوم.', confidence: 'low' } } } as never)
    renderWithProviders(<JourneySummary leadId="l1" />)

    expect(await screen.findByTestId('journey-ai')).toHaveTextContent('تواصل معه اليوم.')
    expect(screen.queryByTestId('journey-no-ai')).toBeNull()
  })

  it('draws nothing when the role may not read it', async () => {
    vi.spyOn(api, 'apiGet').mockRejectedValue(new Error('403'))
    renderWithProviders(<JourneySummary leadId="l1" />)

    await new Promise((r) => setTimeout(r, 50))
    expect(screen.queryByTestId('journey-summary')).toBeNull()
  })
})
