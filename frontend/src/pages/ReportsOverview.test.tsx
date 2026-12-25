import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { ReportsPage } from './Reports'

const dash = (total: number, won: number, conversion: number | null) => ({
  velocity: [], timeline: [],
  summary: { total_leads: total, new: 0, contacted: 0, qualified: 0, appointments: 0, won, lost: 2, conversion_rate: conversion, hot_leads: 3, unassigned: 0 },
  today: {}, charts: { by_platform: [{ key: 'meta', label: 'meta', count: total }], by_status: [], by_campaign: [], trend: [] },
  funnel: [{ key: 'total', count: total, of_total: 100, from_previous: 100 }, { key: 'contacted', count: Math.round(total / 2), of_total: 50, from_previous: 50 }, { key: 'won', count: won, of_total: 10, from_previous: 20 }],
  quality: [{ key: 'hot', count: 3, share: 100 }],
  response_time: { buckets: [], contacted: 0, uncontacted: 0, average_seconds: null, median_seconds: null },
  filters: { projects: [], users: [] },
})

describe('the reports overview is one board', () => {
  beforeEach(async () => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['projects.view', 'leads.view', 'leads.export', 'dashboard.view', 'analytics.view', 'automation.view'] } as unknown as User })
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockImplementation((url: string, params?: Record<string, unknown>) => {
      if (url === '/dashboard') return Promise.resolve(params?.date_to && String(params.date_from) < '2026-01-01' ? dash(10, 1, 10) : dash(20, 4, 20)) as never
      return Promise.resolve({ items: [], next: null, meta: {}, data: [] }) as never
    })
  })

  it('draws the funnel and the trends in one card, with no tab bar of rings and tiles above them', async () => {
    renderWithProviders(<ReportsPage />)
    const board = await screen.findByTestId('report-overview')
    expect(board.querySelector('[data-testid="funnel-overall"]')).not.toBeNull()
    expect(board.querySelector('[data-testid="report-trends"]')).not.toBeNull()
    expect(board.querySelector('[data-testid="trend-conversion"]')).not.toBeNull()
    expect(screen.queryByTestId('report-rates')).toBeNull()
    expect(screen.queryByTestId('report-kpi-total')).toBeNull()
  })
})

describe('the report views are grouped by question', () => {
  it('shows a few group pills with the views of the open group as chips, not thirteen tabs', async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockResolvedValue({ items: [], filters: { projects: [], users: [] }, data: [] } as never)
    renderWithProviders(<ReportsPage />)
    const bar = await screen.findByTestId('report-tabs')
    expect(bar.querySelectorAll('button').length).toBeLessThanOrEqual(4)
    expect(screen.getByTestId('report-subtabs').querySelector('[data-testid="tab-overview"]')).not.toBeNull()
  })
})
