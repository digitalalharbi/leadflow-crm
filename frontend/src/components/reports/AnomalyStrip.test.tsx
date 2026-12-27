import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

vi.mock('@/features/insights', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/insights')>()),
  fetchInsights: () => Promise.resolve({
    cards: [],
    anomalies: [
      { id: 'a1', kind: 'lead_spike', subject: null, severity: 'critical', observed: 45, expected: 10, detected_on: '2026-12-26', change_pct: 350, href: '/leads?date_from=2026-12-25&date_to=2026-12-25', driver: { platform: 'tiktok', observed: 35, expected: 0 }, why: { rule: 'lead_spike', baseline_days: 14, sample: 45, threshold: null, threshold_unit: null, confidence: 'medium' } },
      { id: 'a2', kind: 'cpl_spike', subject: null, severity: 'warning', observed: 30, expected: 0, detected_on: '2026-12-26', change_pct: null, href: null, driver: null },
    ],
  }),
}))

import { AnomalyStrip } from './AnomalyStrip'

describe('AnomalyStrip', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows how far, who moved it, and a link to the real list; a missing base is a dash, never a number', async () => {
    renderWithProviders(<AnomalyStrip />)
    const spike = await screen.findByTestId('report-anomaly-lead_spike')
    expect(spike).toHaveAttribute('href', '/leads?date_from=2026-12-25&date_to=2026-12-25')
    expect(screen.getByTestId('anomaly-driver-lead_spike')).toHaveTextContent('35')
    expect(spike.querySelector('[data-testid="change-pill"]')).toHaveAttribute('data-kind', 'good')
    expect(screen.getByTestId('anomaly-why-lead_spike')).toHaveTextContent('45')
    const cpl = screen.getByTestId('report-anomaly-cpl_spike')
    expect(cpl.tagName).toBe('SPAN')
    expect(cpl.querySelector('[data-testid="change-pill"]')).toHaveAttribute('data-kind', 'none')
  })
})
