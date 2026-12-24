import { describe, expect, it, vi, beforeAll } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { DestinationsPanel } from './DestinationsPanel'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const KINDS = [
  { kind: 'meta', label: 'Meta', browser: true, server: true, config: ['pixel_id'], credentials: ['access_token'], conversion_platform: 'meta', from_approval: ['access_token'] },
  { kind: 'ga4', label: 'GA4', browser: true, server: true, config: ['measurement_id'], credentials: ['api_secret'], conversion_platform: null, from_approval: [] },
]

describe('DestinationsPanel credentials', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  function mock() {
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.includes('catalogue')) return { kinds: KINDS, events: [], default_events: [], platform_events: [] } as never
      return { destinations: [] } as never
    })
  }

  it('does not ask for a token the approved ad account already supplies', async () => {
    mock()
    renderWithProviders(<DestinationsPanel canEdit />)
    fireEvent.click(await screen.findByTestId('new-destination'))

    // Meta's server token comes from the approval, so there is no field to type it in.
    fireEvent.click(await screen.findByTestId('destination-kind-meta'))
    expect(await screen.findByTestId('credential-derived-access_token')).toBeInTheDocument()
    expect(screen.queryByTestId('credential-access_token')).not.toBeInTheDocument()

    // A kind with no approval to borrow from still asks for its own secret.
    fireEvent.click(screen.getByTestId('destination-kind-ga4'))
    expect(await screen.findByTestId('credential-api_secret')).toBeInTheDocument()
    expect(screen.queryByTestId('credential-derived-api_secret')).not.toBeInTheDocument()
  })
})
