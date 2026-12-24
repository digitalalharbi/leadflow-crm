import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { DataQualityPage } from './DataQuality'

const report = {
  total_issues: 7,
  total_leads: 40,
  checked_at: '2026-12-24T10:00:00Z',
  integrations: [],
  checks: [
    { key: 'missing_campaign', count: 5, filter: { data_issue: 'missing_campaign' }, group: 'attribution', fix: { kind: 'repair', repair: 'attribution' }, total: null, breakdown: [{ key: 'snapchat', count: 4 }, { key: 'tiktok', count: 1 }] },
    { key: 'sync_failures', count: 1, filter: {}, group: 'sync', fix: { kind: 'integrations', to: '/integrations' }, total: 4, breakdown: [{ key: 'u1', label: 'مصدر تيك توك', provider: 'tiktok', minutes: 190 }] },
    { key: 'duplicates', count: 0, filter: { data_issue: 'duplicates' }, group: 'duplicates', fix: { kind: 'repair', repair: 'duplicates' }, total: null, breakdown: [] },
  ],
}

describe('DataQualityPage', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) => {
      if (url === '/data-quality') return Promise.resolve(report) as never
      if (url === '/data-quality/attribution-gaps') return Promise.resolve({ total: 0, sampled: 0, by_platform: {}, reasons: [] }) as never
      if (url === '/data-quality/repairs/applied') return Promise.resolve([]) as never
      if (url === '/data-quality/repairs') return Promise.resolve({ kinds: [], can_apply: false, undo_days: 14 }) as never
      return Promise.resolve({ items: [], next: null, meta: {} }) as never
    })
  })

  it('names the fix on every card that has a problem, and none on a clean one', async () => {
    renderWithProviders(<DataQualityPage />)

    expect((await screen.findByTestId('check-missing_campaign-fix')).getAttribute('data-fix')).toBe('repair')
    expect(screen.getByTestId('check-sync_failures-fix').getAttribute('data-fix')).toBe('integrations')
    expect(screen.queryByTestId('check-duplicates-fix')).toBeNull()
  })

  it('splits the unattributed leads by platform and shows how long a source has been quiet', async () => {
    renderWithProviders(<DataQualityPage />)

    const split = await screen.findByTestId('check-missing_campaign-breakdown')
    expect(split.textContent).toContain('4')
    expect(split.querySelectorAll('li')).toHaveLength(2)
    expect(screen.getByTestId('check-sync_failures-breakdown').textContent).toContain('مصدر تيك توك')
  })

  it('opens a source problem on the integrations screen, not on a leads list', async () => {
    renderWithProviders(<DataQualityPage />)

    expect((await screen.findByTestId('check-sync_failures')).getAttribute('href')).toBe('/integrations')
    expect(screen.getByTestId('check-missing_campaign').getAttribute('href')).toBe('/leads?data_issue=missing_campaign')
  })
})
