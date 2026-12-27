import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { EntryLevels } from './EntryLevels'

describe('EntryLevels', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('keeps direct and unknown apart, hides empty doors, and shows a click-id rate only where leads exist', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      total: 7,
      levels: [{ key: 'qr', leads: 1, share: 14.3 }, { key: 'link', leads: 2, share: 28.6 }, { key: 'form', leads: 0, share: 0 }, { key: 'platform', leads: 1, share: 14.3 }, { key: 'marked', leads: 1, share: 14.3 }, { key: 'direct', href: '/leads?entry_level=direct&date_from=2026-12-01&date_to=2026-12-30', leads: 1, share: 14.3 }, { key: 'unknown', leads: 1, share: 14.3 }],
      click_ids: [{ platform: 'meta', click_id: 'fbclid', leads: 3, with_id: 1, rate: 33.3 }],
      utm: { leads: 7, complete: 1, rate: 14.3 },
    } as never)
    renderWithProviders(<EntryLevels days={30} />)

    expect(await screen.findByTestId('entry-direct')).toBeInTheDocument()
    expect(screen.getByTestId('entry-unknown')).toBeInTheDocument()
    expect(screen.getByTestId('entry-direct').querySelector('a')).toHaveAttribute('href', '/leads?entry_level=direct&date_from=2026-12-01&date_to=2026-12-30')
    expect(screen.queryByTestId('entry-form')).toBeNull()
    expect(screen.getByTestId('entry-click-meta')).toHaveTextContent('fbclid')
    expect(screen.getByTestId('entry-utm')).toBeInTheDocument()
  })

  it('draws nothing when there are no customers', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ total: 0, levels: [], click_ids: [], utm: { leads: 0, complete: 0, rate: null } } as never)
    renderWithProviders(<EntryLevels days={30} />)
    await new Promise((r) => setTimeout(r, 50))
    expect(screen.queryByTestId('entry-levels')).toBeNull()
  })
})
