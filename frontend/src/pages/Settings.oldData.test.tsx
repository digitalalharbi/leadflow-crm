import { screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { useAuth } from '@/stores/auth'
import { SettingsPage } from './Settings'

// An older workspace: settings saved before the SLA, scoring and quiet-hours fields existed, no lost reasons,
// no custom fields, a very long company name and a custom field whose type was never stored.
const { payload } = vi.hoisted(() => ({
  payload: {
    settings: {
      locale: 'ar', currency: 'SAR', timezone: 'Asia/Riyadh', default_country_code: '966', assignment_mode: 'manual',
      score_warm_threshold: 40, score_hot_threshold: 70, first_contact_target_minutes: null,
    },
    thresholds: undefined,
    branding: { company_name: 'ش'.repeat(120), primary_color: '#0f766e', secondary_color: '#0b4f4a', system_name: null, logo_url: null, support_email: null, support_phone: null },
    lost_reasons: undefined,
    custom_fields: [{ id: 1, key: 'old_field', label: 'ح'.repeat(90) }],
  },
}))

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((path: string) => Promise.resolve(path === '/settings' ? payload : [])),
  apiPatch: vi.fn(), apiPost: vi.fn(),
}))

beforeEach(() => useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['settings.edit', 'settings.view'] } as never }))

describe('settings tabs on an older workspace', () => {
  it('general: cards render and missing values stay empty instead of 0 or NaN', async () => {
    renderWithProviders(<SettingsPage />, { route: '/settings?s=general' })
    expect(await screen.findByTestId('general-cards')).toBeInTheDocument()
    expect(screen.getByTestId('general-locale-card')).toBeInTheDocument()
    expect(screen.getByTestId('general-assignment-card')).toBeInTheDocument()
    expect(document.body.textContent).not.toMatch(/NaN|undefined/)
  })

  it('scoring: the SLA fields a record never had are blank with a dash, not 0', async () => {
    renderWithProviders(<SettingsPage />, { route: '/settings?s=scoring' })
    expect(await screen.findByTestId('scoring-cards')).toBeInTheDocument()
    const times = screen.getByTestId('scoring-times-card')
    for (const input of times.querySelectorAll('input[placeholder="—"]')) expect((input as HTMLInputElement).value).toBe('')
    expect(document.body.textContent).not.toMatch(/NaN|undefined/)
  })

  it('branding: three cards, a long name is kept whole in its field', async () => {
    renderWithProviders(<SettingsPage />, { route: '/settings?s=branding' })
    expect(await screen.findByTestId('branding-cards')).toBeInTheDocument()
    for (const id of ['branding-identity-card', 'branding-colors-card', 'branding-support-card']) expect(screen.getByTestId(id)).toBeInTheDocument()
    expect((screen.getByDisplayValue('ش'.repeat(120)) as HTMLInputElement).value).toHaveLength(120)
  })

  it('leads: a record without lost reasons or a field type still draws both cards', async () => {
    renderWithProviders(<SettingsPage />, { route: '/settings?s=leads' })
    expect(await screen.findByTestId('leads-cards')).toBeInTheDocument()
    expect(screen.getByTestId('lost-reasons-card')).toBeInTheDocument()
    expect(screen.getByTestId('custom-fields-card')).toBeInTheDocument()
    expect(document.body.textContent).not.toMatch(/NaN|undefined/)
  })
})
