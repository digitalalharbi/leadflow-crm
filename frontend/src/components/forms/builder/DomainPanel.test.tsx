import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const fetchLandingDomains = vi.fn()
const claimLandingDomain = vi.fn()
const verifyLandingDomain = vi.fn()
const removeLandingDomain = vi.fn()

vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchLandingDomains: (...a: unknown[]) => fetchLandingDomains(...a),
  claimLandingDomain: (...a: unknown[]) => claimLandingDomain(...a),
  verifyLandingDomain: (...a: unknown[]) => verifyLandingDomain(...a),
  removeLandingDomain: (...a: unknown[]) => removeLandingDomain(...a),
}))

import { DomainPanel } from './DomainPanel'

const pending = { id: 'd1', hostname: 'offers.clinic.sa', status: 'pending' as const, record: { type: 'TXT' as const, name: '_mohtam-verify.offers.clinic.sa', value: 'mohtam-verify=abc' }, verified_at: null, last_checked_at: null, last_result: null, checks: 0, service: 'BLOCKED_EXTERNAL' as const, form: null }

describe('DomainPanel', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); [fetchLandingDomains, claimLandingDomain, verifyLandingDomain, removeLandingDomain].forEach((m) => m.mockReset()) })

  it('claims a domain, shows the record to publish, and says serving is blocked externally', async () => {
    fetchLandingDomains.mockResolvedValue([])
    claimLandingDomain.mockResolvedValue(pending)
    renderWithProviders(<DomainPanel formId="f1" canEdit />)

    expect(await screen.findByTestId('domains-empty')).toBeInTheDocument()
    fetchLandingDomains.mockResolvedValue([pending])
    fireEvent.change(screen.getByTestId('domain-host'), { target: { value: 'offers.clinic.sa' } })
    fireEvent.click(screen.getByTestId('domain-claim'))

    await waitFor(() => expect(claimLandingDomain).toHaveBeenCalledWith({ hostname: 'offers.clinic.sa', form_id: 'f1' }))
    expect(await screen.findByTestId('domain-record-d1')).toHaveTextContent('_mohtam-verify.offers.clinic.sa')
    expect(screen.getByTestId('domain-record-d1')).toHaveTextContent('mohtam-verify=abc')
    expect(screen.getByTestId('domain-service-d1')).toHaveTextContent('BLOCKED_EXTERNAL')
  })

  it('verifies, and a proven domain no longer asks for the record', async () => {
    fetchLandingDomains.mockResolvedValue([pending])
    verifyLandingDomain.mockResolvedValue({ domain: { ...pending, status: 'verified' }, result: 'ok' })
    renderWithProviders(<DomainPanel formId="f1" canEdit />)

    await screen.findByTestId('domain-d1')
    fetchLandingDomains.mockResolvedValue([{ ...pending, status: 'verified' }])
    fireEvent.click(screen.getByTestId('domain-verify-d1'))

    await waitFor(() => expect(verifyLandingDomain).toHaveBeenCalledWith('d1'))
    await waitFor(() => expect(screen.getByTestId('domain-d1')).toHaveAttribute('data-state', 'verified'))
    expect(screen.queryByTestId('domain-record-d1')).toBeNull()
    expect(screen.getByTestId('domain-service-d1')).toHaveTextContent('BLOCKED_EXTERNAL')
  })

  it('offers no controls to someone who cannot edit', async () => {
    fetchLandingDomains.mockResolvedValue([pending])
    renderWithProviders(<DomainPanel formId="f1" canEdit={false} />)

    await screen.findByTestId('domain-d1')
    expect(screen.queryByTestId('domain-claim')).toBeNull()
    expect(screen.queryByTestId('domain-verify-d1')).toBeNull()
    expect(screen.queryByTestId('domain-remove-d1')).toBeNull()
  })
})
