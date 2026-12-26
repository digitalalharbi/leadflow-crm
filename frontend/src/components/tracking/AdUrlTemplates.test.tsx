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
})
