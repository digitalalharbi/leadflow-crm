import { describe, expect, it, vi, beforeAll } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import { DestinationsPanel } from './DestinationsPanel'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const KINDS = [{ kind: 'meta', label: 'Meta', browser: true, server: true, config: ['pixel_id'], credentials: ['access_token'], conversion_platform: 'meta', from_approval: [] }]

describe('a destination saved before the counts and the event map existed', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('opens without error and shows "—" where nothing was ever counted', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.includes('catalogue')) return { kinds: KINDS, events: ['lead'], default_events: ['lead'], platform_events: [] } as never
      // Old rows: no counts object, no credential list, no events, no config, no project, no last event.
      return { destinations: [{ id: 'd1', kind: 'meta', name: 'قديم', label: 'Meta', is_enabled: true, readiness: 'mystery', browser: true, server: false, deliveries_7d: null, credentials_set: null, events: null, config: null, project: null, last_event_at: null, last_error: null, send_value: true, hash_identifiers: true, consent_mode: 'required' }] } as never
    })
    renderWithProviders(<DestinationsPanel canEdit />)

    expect(await screen.findByTestId('destination-d1')).toBeInTheDocument()
    expect(screen.getByTestId('readiness-d1')).toBeInTheDocument()
    fireEvent.click(within(screen.getByTestId('destination-d1')).getAllByRole('button')[0])

    const week = await screen.findByTestId('destination-deliveries')
    expect(week.textContent).toContain('—')
    expect(week.textContent).not.toMatch(/NaN|null|undefined/)
    expect(await screen.findByTestId('credential-access_token')).toBeInTheDocument()
  })
})
