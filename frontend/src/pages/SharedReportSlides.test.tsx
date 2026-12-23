import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ReportView } from './SharedReport'
import type { SharedReportData } from '@/features/reportShares'

const data: SharedReportData = {
  report: { name: 'تقرير', template: 'client', days: 30, from: '2026-11-20', to: '2026-12-19', generated_at: '2026-12-19T10:00:00Z', currency: 'SAR', compare: false, refresh_seconds: 60 },
  sections: ['kpi_volume', 'funnel', 'platforms'],
  workspace: { name: null, color: null, logo_url: null },
  kpis: { leads: 10 },
  funnel: [{ key: 'leads', count: 10, rate: 100, lost: null }, { key: 'won', count: 1, rate: 10, lost: 90 }],
  platforms: [{ key: 'meta', leads: 10 }],
}

describe('a report opens as a page and reads as slides', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows every section as a page by default, with no slide controls', () => {
    renderWithProviders(<ReportView data={data} />)
    expect(screen.getByTestId('shared-view-page')).toHaveAttribute('aria-checked', 'true')
    expect(screen.queryByTestId('shared-slides-nav')).toBeNull()
    expect(document.querySelectorAll('[data-section]:not(.hidden)').length).toBe(3)
  })

  it('slides show one section at a time and move with next and previous', () => {
    renderWithProviders(<ReportView data={data} />)
    fireEvent.click(screen.getByTestId('shared-view-slides'))
    expect(screen.getByTestId('shared-slide-count')).toHaveTextContent('1 / 3')
    expect(document.querySelectorAll('[data-section]:not(.hidden)').length).toBe(1)
    expect(screen.getByTestId('shared-slide-prev')).toBeDisabled()
    fireEvent.click(screen.getByTestId('shared-slide-next'))
    expect(screen.getByTestId('shared-slide-count')).toHaveTextContent('2 / 3')
    fireEvent.click(screen.getByTestId('shared-slide-next'))
    expect(screen.getByTestId('shared-slide-next')).toBeDisabled()
    fireEvent.click(screen.getByTestId('shared-view-page'))
    expect(screen.queryByTestId('shared-slides-nav')).toBeNull()
  })

  it('a report with one section offers no view choice', () => {
    renderWithProviders(<ReportView data={{ ...data, sections: ['funnel'] }} />)
    expect(screen.queryByTestId('shared-view')).toBeNull()
  })

  it('opens as slides when the owner chose slides', () => {
    renderWithProviders(<ReportView data={{ ...data, report: { ...data.report, default_view: 'slides' } }} />)
    expect(screen.getByTestId('shared-view-slides')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByTestId('shared-slides-nav')).toBeInTheDocument()
  })
})

describe('a reader narrows a shared report to a platform', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  const withOptions: SharedReportData = { ...data, report: { ...data.report, platform_options: ['meta', 'snapchat'], platform_picked: [] } }

  it('offers a chip per platform and asks the server for the one chosen', () => {
    const onPlatform = vi.fn()
    renderWithProviders(<ReportView data={withOptions} platform="" onPlatform={onPlatform} />)
    expect(screen.getByTestId('shared-platform-all')).toHaveAttribute('aria-pressed', 'true')
    fireEvent.click(screen.getByTestId('shared-platform-snapchat'))
    expect(onPlatform).toHaveBeenCalledWith('snapchat')
  })

  it('shows no chips with one platform, or where the page cannot refetch (the owner preview)', () => {
    renderWithProviders(<ReportView data={{ ...withOptions, report: { ...withOptions.report, platform_options: ['meta'] } }} platform="" onPlatform={vi.fn()} />)
    expect(screen.queryByTestId('shared-platform')).toBeNull()
  })

  it('has no chips in a preview that cannot narrow', () => {
    renderWithProviders(<ReportView data={withOptions} />)
    expect(screen.queryByTestId('shared-platform')).toBeNull()
  })

  it('offers a download only when the owner allowed it', () => {
    const { unmount } = renderWithProviders(<ReportView data={data} download={{ token: 't' }} />)
    expect(screen.queryByTestId('shared-download')).toBeNull()
    unmount()
    renderWithProviders(<ReportView data={{ ...data, report: { ...data.report, allow_download: true } }} download={{ token: 't' }} />)
    expect(screen.getByTestId('shared-download-xlsx')).toBeInTheDocument()
    expect(screen.getByTestId('shared-download-csv')).toBeInTheDocument()
  })
})
