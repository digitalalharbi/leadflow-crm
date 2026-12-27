import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { AdUrlTemplates } from './AdUrlTemplates'

describe('AdUrlTemplates', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('offers the link per platform, and says so when a platform has no confirmed placeholder', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      url: 'https://m.test/t/abc', platforms: [
        { platform: 'meta', kind: 'query', params: 'mt_ad_id={{ad.id}}', ad_url: 'https://m.test/t/abc?mt_ad_id={{ad.id}}', fields: {}, unconfirmed: [] },
        { platform: 'x', kind: 'query', params: null, ad_url: null, fields: {}, unconfirmed: ['campaign_id', 'ad_id'] },
      ],
    } as never)
    renderWithProviders(<AdUrlTemplates uuid="u1" />)

    expect(await screen.findByTestId('ad-url-copy')).toBeInTheDocument()
    expect(screen.queryByTestId('ad-url-unconfirmed')).toBeNull()
    fireEvent.click(screen.getByTestId('ad-url-x'))
    expect(screen.getByTestId('ad-url-none')).toBeInTheDocument()
    expect(screen.queryByTestId('ad-url-copy')).toBeNull()
    expect(screen.getByTestId('ad-url-unconfirmed')).toHaveAttribute('title', expect.stringContaining('campaign_id'))
  })

  it('marks every platform that has an unconfirmed macro with the question mark, listing each one, and no other', async () => {
    const platforms = [
      { platform: 'meta', unconfirmed: [] }, { platform: 'tiktok', unconfirmed: ['ad_id'] }, { platform: 'snapchat', unconfirmed: ['ad_name'] },
      { platform: 'google', unconfirmed: ['campaign_name', 'adset_name', 'ad_name'] }, { platform: 'linkedin', unconfirmed: ['campaign_id'] },
      { platform: 'x', unconfirmed: ['campaign_id', 'adset_id', 'ad_id'] },
    ].map((p) => ({ ...p, kind: 'query', params: 'mt_ad_id=1', ad_url: 'https://m.test/t/abc?mt_ad_id=1', fields: {} }))
    vi.spyOn(api, 'apiGet').mockResolvedValue({ url: 'https://m.test/t/abc', platforms } as never)
    renderWithProviders(<AdUrlTemplates uuid="u1" />)
    await screen.findByTestId('ad-url-meta')

    for (const p of platforms) {
      fireEvent.click(screen.getByTestId(`ad-url-${p.platform}`))
      const mark = screen.queryByTestId('ad-url-unconfirmed')
      if (p.unconfirmed.length === 0) { expect(mark).toBeNull(); continue }
      for (const key of p.unconfirmed) expect(mark).toHaveAttribute('title', expect.stringContaining(key))
    }
  })
})
