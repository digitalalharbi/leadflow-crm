import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { MobileAdLine } from './MobileAdLine'
import type { Lead } from '@/types/api'

const base = { campaign_name: 'حملة', campaign_id: 'C1', adset_name: 'مجموعة', adset_id: null, ad_name: 'إعلان', ad_id: 'A1', form_name: 'نموذج', custom_fields: [] } as unknown as Lead
const mount = (lead: Lead) => render(<MemoryRouter><MobileAdLine lead={lead} /></MemoryRouter>)

describe('mobile ad line', () => {
  it('draws campaign > ad set > ad, links only the steps that carry the platform id', () => {
    mount(base)
    expect(screen.getByTestId('mobile-ad-campaign').getAttribute('href')).toBe('/leads?campaign_id=C1')
    expect(screen.getByTestId('mobile-ad-ad').getAttribute('href')).toBe('/leads?ad_id=A1')
    expect(screen.getByTestId('mobile-ad-ad_set').getAttribute('href')).toBeNull()
  })

  it('renders nothing when there is no ad at all', () => {
    const { container } = mount({ campaign_name: null, adset_name: null, ad_name: null, form_name: null, custom_fields: [] } as unknown as Lead)
    expect(container.firstChild).toBeNull()
  })
})
