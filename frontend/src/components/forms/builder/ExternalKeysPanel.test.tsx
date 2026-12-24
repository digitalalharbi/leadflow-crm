import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const fetchFormKeys = vi.fn()
const createFormKey = vi.fn()
const revokeFormKey = vi.fn()

vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchFormKeys: (...a: unknown[]) => fetchFormKeys(...a),
  createFormKey: (...a: unknown[]) => createFormKey(...a),
  revokeFormKey: (...a: unknown[]) => revokeFormKey(...a),
}))

import { ExternalKeysPanel } from './ExternalKeysPanel'

const key = { id: 'k1', name: 'موقع العيادة', prefix: 'mtpk_AbCd', origins: ['https://www.clinic.sa'], status: 'active' as const, last_used_at: null, accepted: 3, refused: 1, created_at: null, revoked_at: null }

describe('ExternalKeysPanel', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); fetchFormKeys.mockReset(); createFormKey.mockReset(); revokeFormKey.mockReset() })

  it('makes a key, shows the key and the secret once, and never lists them afterwards', async () => {
    fetchFormKeys.mockResolvedValue([])
    createFormKey.mockResolvedValue({ key, public_key: 'mtpk_' + 'a'.repeat(32), signing_secret: 'mtsk_' + 'b'.repeat(40) })
    renderWithProviders(<ExternalKeysPanel formId="f1" canEdit published />)

    expect(await screen.findByTestId('keys-empty')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('new-key'))
    fireEvent.change(screen.getByTestId('key-name'), { target: { value: 'موقع العيادة' } })
    fireEvent.change(screen.getByTestId('key-origin'), { target: { value: 'https://www.clinic.sa' } })
    fireEvent.click(screen.getByTestId('key-add-origin'))
    expect(screen.getByTestId('key-origin-list')).toHaveTextContent('https://www.clinic.sa')
    fireEvent.click(screen.getByTestId('key-create'))

    await waitFor(() => expect(createFormKey).toHaveBeenCalledWith('f1', { name: 'موقع العيادة', origins: ['https://www.clinic.sa'] }))
    expect(await screen.findByTestId('made-public')).toHaveTextContent('mtpk_' + 'a'.repeat(32))
    expect(screen.getByTestId('made-secret')).toHaveTextContent('mtsk_')

    fetchFormKeys.mockResolvedValue([key])
    fireEvent.click(screen.getByTestId('made-done'))
    expect(screen.queryByTestId('made-key')).toBeNull()
    expect(screen.queryByText(/mtsk_/)).toBeNull()
  })

  it('revokes only on the second press, and offers nothing to someone who cannot edit', async () => {
    fetchFormKeys.mockResolvedValue([key])
    revokeFormKey.mockResolvedValue(undefined)
    const { unmount } = renderWithProviders(<ExternalKeysPanel formId="f1" canEdit published />)

    expect(await screen.findByTestId('key-stats-k1')).toHaveTextContent('3')
    fireEvent.click(screen.getByTestId('key-revoke-k1'))
    expect(revokeFormKey).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('key-confirm-k1'))
    await waitFor(() => expect(revokeFormKey).toHaveBeenCalledWith('f1', 'k1'))
    unmount()

    renderWithProviders(<ExternalKeysPanel formId="f1" canEdit={false} published={false} />)
    await screen.findByTestId('key-k1')
    expect(screen.queryByTestId('new-key')).toBeNull()
    expect(screen.queryByTestId('key-revoke-k1')).toBeNull()
    expect(screen.getByTestId('keys-unpublished')).toBeInTheDocument()
  })
})
