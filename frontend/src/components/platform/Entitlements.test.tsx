import { beforeAll, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { Entitlements } from './SubscriptionManager'
import type { PlatformSubscription } from './types'
import i18n from '@/i18n'

const sub = { extra_seats: 0, seat_limit_override: null, limit_overrides: { storage_mb: 500 }, addons: [], features: ['api'], modules: ['leads', 'reports'], disabled_modules: [] } as unknown as PlatformSubscription

describe('Entitlements', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('limits are chips: plan default or custom, and only a custom limit shows a number', () => {
    const onSave = vi.fn()
    render(<Entitlements sub={sub} pending={false} onSave={onSave} />)
    expect(screen.queryByTestId('limit-projects-input')).toBeNull()
    expect(screen.getByTestId('limit-storage_mb-input')).toHaveValue(500)
    fireEvent.click(screen.getByTestId('limit-projects-custom'))
    fireEvent.change(screen.getByTestId('limit-projects-input'), { target: { value: '40' } })
    fireEvent.click(screen.getByTestId('limit-storage_mb-plan'))
    fireEvent.click(screen.getByTestId('extra-seats-plus'))
    fireEvent.click(screen.getByTestId('extra-seats-plus'))
    fireEvent.click(screen.getByTestId('extra-seats-minus'))
    fireEvent.click(screen.getByTestId('seat-override-custom'))
    fireEvent.change(screen.getByTestId('seat-override-input'), { target: { value: '7' } })
    fireEvent.click(screen.getByTestId('module-reports'))
    fireEvent.click(screen.getByTestId('entitlements-save'))
    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ extra_seats: 1, seat_limit_override: 7, limit_overrides: { projects: 40 }, disabled_modules: ['reports'] }))
  })
})

describe('Entitlements on an older company', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('a company with no overrides, no modules list and no add-ons still renders every limit as "by plan" and saves nulls', () => {
    const old = { extra_seats: 0, seat_limit_override: null, limit_overrides: null, addons: [], features: [], modules: undefined, disabled_modules: undefined } as unknown as PlatformSubscription
    const onSave = vi.fn()
    render(<Entitlements sub={old} pending={false} onSave={onSave} />)
    for (const key of ['projects', 'leads_per_month', 'storage_mb', 'seat-override']) {
      const card = screen.getByTestId(key === 'seat-override' ? key : `limit-${key}`)
      expect(card).toHaveAttribute('data-custom', 'false')
    }
    expect(screen.getByTestId('extra-seats-value')).toHaveTextContent('0')
    fireEvent.click(screen.getByTestId('entitlements-save'))
    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ seat_limit_override: null, limit_overrides: null, disabled_modules: [] }))
  })
})
