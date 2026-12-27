import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { SourceCard, type SourceCardActions } from './SourceCard'
import type { IntegrationCard } from '@/types/api'

const no = () => false
const actions = { connect: vi.fn(), connecting: no, authorizeMeta: vi.fn(), authorizing: false, openAccount: vi.fn(), sync: vi.fn(), syncing: no, importHistory: vi.fn(), importingHistory: no, probe: vi.fn(), probing: no } as unknown as SourceCardActions

const card = (over: Partial<IntegrationCard>): IntegrationCard => ({
  provider: 'google_ads', required_credentials: ['google_key'], pulls_leads: false, status: 'connected', integration: null, ...over,
}) as IntegrationCard

describe('SourceCard shows proof, not just a link', () => {
  it('says nothing has arrived for a connection with no evidence', () => {
    renderWithProviders(<SourceCard card={card({ evidence: 'none' })} actions={actions} />)
    expect(screen.getByTestId('card-state-google_ads').textContent).toMatch(/لم يصل شيء|Nothing has arrived/)
  })

  it('keeps the ordinary connected label once something arrived', () => {
    renderWithProviders(<SourceCard card={card({ evidence: 'received' })} actions={actions} />)
    expect(screen.getByTestId('card-state-google_ads').textContent).not.toMatch(/لم يصل شيء|Nothing has arrived/)
  })
})
