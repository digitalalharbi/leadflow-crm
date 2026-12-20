import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

const createShare = vi.fn()
const shareAction = vi.fn()

vi.mock('@/features/reportShares', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/reportShares')>()),
  createShare: (...args: unknown[]) => createShare(...args),
  shareAction: (...args: unknown[]) => shareAction(...args),
}))

import { ReportGallery } from './ShareTab'

const preset = (key: string) => ({ key, template: 'executive', days: 30, compare: false, refresh_seconds: 60, audience: key, needs_partner: false, sections: {}, layout: [] }) as never

describe('ReportGallery', () => {
  beforeEach(async () => {
    createShare.mockReset().mockResolvedValue({ share: { id: 's1', url: 'https://x/r/abc' } })
    shareAction.mockReset().mockResolvedValue({ share: { id: 's1', url: 'https://x/r/abc', kind: 'snapshot' } })
    await i18n.changeLanguage('ar')
  })

  it('makes a live link from a ready-made report in one tap', async () => {
    const onMade = vi.fn()
    renderWithProviders(<ReportGallery presets={[preset('sales')]} onMade={onMade} onCustom={() => {}} />)
    fireEvent.click(screen.getByTestId('gallery-live-sales'))
    await waitFor(() => expect(onMade).toHaveBeenCalled())
    expect(createShare).toHaveBeenCalledWith({ name: expect.any(String), preset: 'sales' })
    expect(shareAction).not.toHaveBeenCalled()
  })

  it('makes a saved copy by freezing the new report', async () => {
    const onMade = vi.fn()
    renderWithProviders(<ReportGallery presets={[preset('sales')]} onMade={onMade} onCustom={() => {}} />)
    fireEvent.click(screen.getByTestId('gallery-saved-sales'))
    await waitFor(() => expect(onMade).toHaveBeenCalledWith(expect.objectContaining({ kind: 'snapshot' })))
    expect(shareAction).toHaveBeenCalledWith('s1', 'snapshot')
  })

  it('falls back to the plain empty state when no ready-made report is offered', () => {
    renderWithProviders(<ReportGallery presets={[]} onMade={() => {}} onCustom={() => {}} />)
    expect(screen.queryByTestId('report-gallery')).toBeNull()
  })
})
