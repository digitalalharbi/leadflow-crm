import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const fetchFormVersions = vi.fn()
const restoreFormVersion = vi.fn()

vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchFormVersions: (...args: unknown[]) => fetchFormVersions(...args),
  restoreFormVersion: (...args: unknown[]) => restoreFormVersion(...args),
}))

import { VersionsPanel } from './VersionsPanel'

const versions = [
  { id: 'v2', version: 2, variant: 'A', published_at: '2026-12-20T10:00:00Z', published_by: 'منى', is_live: true, submissions: 12 },
  { id: 'v1', version: 1, variant: 'A', published_at: '2026-12-10T10:00:00Z', published_by: null, is_live: false, submissions: 4 },
]

describe('VersionsPanel', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); fetchFormVersions.mockReset(); restoreFormVersion.mockReset() })

  it('lists every published version and restores one only after a second press', async () => {
    fetchFormVersions.mockResolvedValue(versions)
    restoreFormVersion.mockResolvedValue({ id: 'f1' })
    const onRestored = vi.fn()
    renderWithProviders(<VersionsPanel formId="f1" canEdit onRestored={onRestored} />)

    expect(await screen.findByTestId('version-2')).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('version-restore-1'))
    expect(restoreFormVersion).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('version-confirm-1'))

    await waitFor(() => expect(restoreFormVersion).toHaveBeenCalledWith('f1', 'v1'))
    await waitFor(() => expect(onRestored).toHaveBeenCalledWith({ id: 'f1' }, 1))
  })

  it('offers no restore to someone who cannot edit, and says so when nothing was published', async () => {
    fetchFormVersions.mockResolvedValue(versions)
    const { unmount } = renderWithProviders(<VersionsPanel formId="f1" canEdit={false} onRestored={vi.fn()} />)
    await screen.findByTestId('version-1')
    expect(screen.queryByTestId('version-restore-1')).toBeNull()
    unmount()

    fetchFormVersions.mockResolvedValue([])
    renderWithProviders(<VersionsPanel formId="f1" canEdit onRestored={vi.fn()} />)
    expect(await screen.findByText(i18n.t('hub.versions.empty'))).toBeInTheDocument()
  })
})
