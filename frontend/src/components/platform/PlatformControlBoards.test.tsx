import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { UsageBoard } from './UsageBoard'
import { ServiceCentre } from './ServiceCentre'
import { flattenChanges } from './SupportAndAudit'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import * as readiness from '@/features/readiness'
import i18n from '@/i18n'

const meter = (used: number, limit: number | null) => ({ used, limit, alert: false, over: false })

const USAGE = {
  month: '2026-12',
  ai: { state: 'open', monthly_call_cap: 500, platform_calls: 20, plan_quotas: { starter: 10 } },
  workspaces: [{
    id: 'w1', name: 'Alpha Realty', plan: 'starter',
    ai: { used: 9, limit: 10, input_tokens: 100, output_tokens: 50, reason: null },
    meters: { seats: meter(2, 3), projects: meter(1, null), leads_per_month: meter(95, 100), storage_mb: meter(1, null) },
  }],
}

describe('the owner control boards', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => vi.restoreAllMocks())

  it('the quota sheet walks plan, value, confirm and saves the plan quota through the audited settings route', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.endsWith('/usage')) return USAGE
      return { plans: [{ id: 1, key: 'starter', name: 'Starter', is_active: true, limits: {}, features: [], included_seats: 3 }] }
    })
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({})
    renderWithProviders(<UsageBoard />)

    expect(await screen.findByTestId('usage-board')).toBeInTheDocument()
    expect(screen.getByTestId('usage-cap')).toHaveTextContent('500')
    fireEvent.click(screen.getByTestId('usage-edit'))
    fireEvent.click(await screen.findByTestId('quota-plan-starter'))
    await waitFor(() => expect(screen.getByTestId('quota-sheet-next')).not.toBeDisabled())
    fireEvent.click(screen.getByTestId('quota-sheet-next'))
    fireEvent.change(await screen.findByTestId('quota-value'), { target: { value: '25' } })
    fireEvent.click(screen.getByTestId('quota-sheet-next'))
    expect(await screen.findByTestId('quota-confirm')).toHaveTextContent('25')
    fireEvent.click(screen.getByTestId('quota-sheet-done'))

    await waitFor(() => expect(patch).toHaveBeenCalledWith('/super-admin/settings', { values: { 'ai.plan_quotas': JSON.stringify({ starter: 25 }) } }))
  })

  it('the service centre draws platform health with the failure class and never a raw message', async () => {
    vi.spyOn(readiness, 'fetchReadiness').mockResolvedValue({ items: [], infrastructure: [] } as never)
    vi.spyOn(api, 'apiGet').mockImplementation(async (path: string) => {
      if (path.endsWith('/oauth-apps')) return { providers: [], services: [] }
      if (path.endsWith('/service-health')) {
        return { platforms: [{ platform: 'meta', connections: 2, live: 1, sandbox: 1, failing: 1, error_rate: 0.5, error_classes: { sign_in: 1 }, last_sync_ok_at: null, last_test_ok_at: null }] }
      }
      return { totals: { failed_24h: 0, failed_window: 0, classes: 0 }, worker_heartbeat_age_seconds: 5, classes: [], queues: [], window_days: 7, connection: 'redis' }
    })
    renderWithProviders(<ServiceCentre />)

    const card = await screen.findByTestId('health-meta')
    expect(card).toHaveTextContent('50%')
    expect(card).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('health-fix-meta')).toBeInTheDocument()
  })

  it('flattenChanges shows name/value pairs, masks key-like names and clips long values', () => {
    const pairs = flattenChanges({ plan: { price: 10, api_key: 'sk-live-123' }, note: 'x'.repeat(120), tags: ['a', 'b'], gone: null })
    const map = Object.fromEntries(pairs)

    expect(map['plan.price']).toBe('10')
    expect(map['plan.api_key']).toBe('••••')
    expect(map.note).toHaveLength(81)
    expect(map.tags).toBe('a, b')
    expect(map.gone).toBe('—')
    expect(JSON.stringify(pairs)).not.toContain('sk-live-123')
  })
})
