import { describe, expect, it, vi, beforeAll } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { ReadinessPage } from './Readiness'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const item = (key: string, state: string, blocker: string | null = null) => ({
  key, state, blocker, evidence: [], checks: [], children: [], steps: [], last_commissioning: null,
})
const REPORT = {
  scope: 'platform',
  deployment: { kind: 'local', url: 'http://localhost', environment: 'local', https: false, public_host: false },
  ladder: {}, infrastructure: [], infrastructure_summary: {}, summary: {}, providers: [],
  items: [item('mail', 'live_verified'), item('google', 'ready'), item('domain', 'external_verification_required'), item('automation', 'ready')],
}

describe('Readiness filter', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('shows exactly the rows a chosen word counts', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(REPORT as never)
    renderWithProviders(<ReadinessPage />)

    expect(await screen.findAllByTestId(/^readiness-(mail|google|domain|automation)$/)).toHaveLength(4)
    // Two rows are "partial": the chip says 2, and choosing it leaves two cards.
    const chip = screen.getByTestId('readiness-filter-partial')
    expect(chip).toHaveTextContent('2')
    fireEvent.click(chip)
    expect(screen.getAllByTestId(/^readiness-(mail|google|domain|automation)$/)).toHaveLength(2)
    // A word with no rows has no chip at all.
    expect(screen.queryByTestId('readiness-filter-error')).toBeNull()
  })
})
