import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ContentBoard, ContentSection, SiteBoard, SiteSection } from './ContentSiteBoards'
import type { Ctx } from './ReportSections'
import type { SharedReportData } from '@/features/reportShares'

const ctx = (data: Partial<SharedReportData>): Ctx => ({ data: { report: { currency: 'SAR' }, ...data } as SharedReportData, money: (v) => String(v ?? '—'), num: (v) => String(v ?? 0) })

describe('content and site boards', () => {
  it('draws one ring + ranked board per section and offers only the figures the server sent', async () => {
    await i18n.changeLanguage('ar')
    renderWithProviders(<ContentSection ctx={ctx({ content: [{ name: 'إعلان أ', platform: 'meta', leads: 4, qualified: 2, won: 1, ctr: 1.5, fatigue: null }] })} />)
    expect(screen.getByTestId('content-board')).toBeTruthy()
    expect(screen.queryByTestId('ranked-metric-spend')).toBeNull()
    expect(screen.getByTestId('ranked-metric-ctr')).toBeTruthy()
  })

  it('draws nothing for a section with no rows, and a dash for the standalone board', async () => {
    await i18n.changeLanguage('ar')
    const { container } = renderWithProviders(<><ContentSection ctx={ctx({ content: [] })} /><SiteSection ctx={ctx({ site: [] })} /></>)
    expect(container.querySelector('[data-testid="shared-content"]')).toBeNull()
    renderWithProviders(<SiteBoard rows={[]} />)
    expect(screen.getByTestId('site-board-empty').textContent).toBe('—')
    expect(ContentBoard).toBeDefined()
  })
})
