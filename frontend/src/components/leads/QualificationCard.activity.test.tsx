import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import * as conversations from '@/features/conversations'
import type { Lead, User } from '@/types/api'
import { QualificationDrawer } from './QualificationCard'

const lead = { id: 'l1', full_name: 'عميل', purchase_purpose: null, budget_min: null, budget_max: null } as unknown as Lead

describe('the qualification form follows what the company does', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.spyOn(conversations, 'fetchQualificationOptions').mockResolvedValue({} as never)
  })

  it('a general business is not asked for property facts; a property company is', async () => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [], hidden_elements: ['field.property_type'] } as unknown as User })
    const general = renderWithProviders(<QualificationDrawer lead={lead} open onClose={() => {}} />)
    expect(await screen.findByTestId('q-location')).toBeInTheDocument()
    expect(screen.queryByTestId('q-realestate')).toBeNull()
    expect(screen.queryByTestId('q-property-type')).toBeNull()
    expect(screen.queryByTestId('q-reservation')).toBeNull()
    general.unmount()

    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [], hidden_elements: [] } as unknown as User })
    renderWithProviders(<QualificationDrawer lead={lead} open onClose={() => {}} />)
    expect(await screen.findByTestId('q-realestate')).toBeInTheDocument()
    expect(screen.getByTestId('q-property-type')).toBeInTheDocument()
    expect(screen.getByTestId('q-reservation')).toBeInTheDocument()
  })
})
