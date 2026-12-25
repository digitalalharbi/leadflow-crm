import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { SalesFunnelSection } from './SalesFunnelBoard'
import type { Ctx } from './ReportSections'
import type { SharedReportData } from '@/features/reportShares'

const ctx = (data: Partial<SharedReportData>): Ctx => ({ data: { report: { currency: 'SAR' }, ...data } as SharedReportData, money: (v) => String(v ?? '—'), num: (v) => String(v ?? 0) })
const stages = [{ key: 'leads', count: 10, rate: null, lost: 3 }, { key: 'won', count: 2, rate: 20, lost: null }] as NonNullable<SharedReportData['funnel']>

describe('sales funnel view', () => {
  it('draws the funnel and the lost reasons ranked, in one card', async () => {
    await i18n.changeLanguage('ar')
    renderWithProviders(<SalesFunnelSection ctx={ctx({ sales_funnel: { stages, losses: { total: 3, rows: [{ key: 'price', label: 'السعر', count: 3, share: 100 }] } } })} />)
    expect(screen.getByTestId('shared-sales-funnel')).toBeTruthy()
    expect(screen.getByTestId('sales-funnel-board')).toBeTruthy()
    expect(screen.getByTestId('sales-funnel-losses')).toBeTruthy()
  })

  it('leaves the reasons out when the server did not send them, and offers only the figures it sent', async () => {
    await i18n.changeLanguage('ar')
    const { unmount } = renderWithProviders(<SalesFunnelSection ctx={ctx({ sales_funnel: { stages, losses: null } })} />)
    expect(screen.queryByTestId('sales-funnel-losses')).toBeNull()
    unmount()
    renderWithProviders(<SalesFunnelSection ctx={ctx({ sales_funnel: { stages, losses: { total: 1, rows: [{ key: 'price', label: 'السعر', count: 1 }] } } })} />)
    expect(screen.queryByTestId('ranked-metric-share')).toBeNull()
    expect(screen.getByTestId('ranked-metric-count')).toBeTruthy()
  })
})
