import { describe, expect, it, vi, beforeAll } from 'vitest'
import { screen } from '@testing-library/react'
import { ReadinessPage } from './Readiness'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const REPORT = {
  scope: 'platform',
  deployment: { kind: 'local', url: 'http://localhost', environment: 'local', https: false, public_host: false },
  ladder: {}, items: [], infrastructure: [], infrastructure_summary: {}, summary: {},
  providers: [
    { provider: 'tiktok', status: 'AWAITING_CREDENTIALS' },
    { provider: 'snapchat', status: 'AWAITING_PROVIDER_APPROVAL' },
    { provider: 'linkedin', status: 'READY_TO_CONNECT' },
    { provider: 'wsla', status: 'AWAITING_CREDENTIALS' },
    { provider: 'ai', status: 'CLOSED' },
  ],
}

describe('Readiness providers', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('names every provider and the AI service by where it really stands', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue(REPORT as never)
    renderWithProviders(<ReadinessPage />)

    expect(await screen.findByTestId('provider-tiktok')).toHaveAttribute('data-status', 'AWAITING_CREDENTIALS')
    expect(screen.getByTestId('provider-tiktok')).toHaveTextContent('ينتظر المفاتيح')
    expect(screen.getByTestId('provider-snapchat')).toHaveTextContent('ينتظر اعتماد المزوّد')
    expect(screen.getByTestId('provider-linkedin')).toHaveTextContent('جاهز للربط')
    expect(screen.getByTestId('provider-wsla')).toHaveTextContent('ينتظر المفاتيح')
    expect(screen.getByTestId('provider-ai')).toHaveTextContent('مغلق')
  })
})
