import { describe, expect, it, vi, beforeAll } from 'vitest'
import { screen } from '@testing-library/react'
import { ReadinessPage } from './Readiness'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

// A record from an older server: items without checks, evidence or children; an infrastructure row never checked.
const REPORT = {
  scope: 'platform',
  deployment: { kind: 'local', url: 'http://localhost', environment: 'local', https: false, public_host: false },
  ladder: {}, infrastructure_summary: {}, summary: {}, providers: [],
  items: [{ key: 'mail', state: 'ready', blocker: 'commissioning_failed', commissionable: true }],
  infrastructure: [{ key: 'redis', ladder: 'ready', last_check: null, last_error: 'x'.repeat(200), required_action: null }],
}

describe('readiness on an older record', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('draws cards for rows that lack lists, shows a dash for a check never made, clips a long error with its title', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(REPORT as never)
    renderWithProviders(<ReadinessPage />)

    expect(await screen.findByTestId('readiness-mail')).toHaveAttribute('data-word', 'error')
    expect(screen.getByTestId('infra-redis-checked')).toHaveTextContent('—')
    expect(screen.getByTestId('infra-redis-error').getAttribute('title')).toHaveLength(200)
    expect(document.body.textContent).not.toMatch(/NaN|undefined/)
  })
})
