import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { WeeklyReportsTab } from './WeeklyReportsTab'

const totals = { campaigns: 2, spend: 1000, leads: 20, valid: 18, engaged: 10, qualified: 8, interested: 4, visits: 2, reservations: 1, appointments: 2, won: 1, revenue: 0, cpl: 50, cpql: 125 }

describe('the weekly report opens on the shared boards', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => {
      if (url === '/agent-reports') return Promise.resolve({ reports: [{ id: 'r1', period_from: '2026-12-01', period_to: '2026-12-07', created_at: null, totals }] }) as never
      return Promise.resolve({ report: { id: 'r1', period_from: '2026-12-01', period_to: '2026-12-07', data: {
        totals, previous: { ...totals, leads: 10, spend: null },
        by_platform: [{ platform: 'meta', spend: 600, leads: 12, qualified: 5, won: 1 }, { platform: 'tiktok', spend: 400, leads: 8, qualified: 3, won: 0 }],
        best: [{ id: 'c1', name: 'حملة', platform: 'meta', spend: 600, leads: 12, qualified: 5, won: 1, cpql: 120, qualified_rate: 41 }], worst: [], notes: ['ملاحظة'],
      } } }) as never
    })
  })

  it('draws trends with a dash for a missing earlier figure and a ring + ranked board of platforms', async () => {
    renderWithProviders(<WeeklyReportsTab />)
    fireEvent.click((await screen.findByTestId('weekly-report-card')).querySelector('button')!)
    const trends = await screen.findByTestId('weekly-trends')
    expect(trends.querySelector('[data-testid="trend-leads"]')).not.toBeNull()
    expect(trends.querySelector('[data-testid="trend-spend-before"]')?.textContent).toBe('—')
    expect(screen.getByTestId('weekly-platforms')).toBeInTheDocument()
    expect(screen.getByTestId('report-notes')).toBeInTheDocument()
  })

  it('lists exactly the reports the server returned, one row each', async () => {
    renderWithProviders(<WeeklyReportsTab />)
    await screen.findByTestId('weekly-report-card')
    expect(screen.getAllByTestId('weekly-report-card')).toHaveLength(1)
    expect(screen.getByTestId('weekly-report-list').querySelectorAll('li')).toHaveLength(1)
  })
})
