import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { AftercareData } from '@/features/hub'

const fetchFormAftercare = vi.fn()

vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchFormAftercare: (...args: unknown[]) => fetchFormAftercare(...args),
}))

import { FormAftercare } from './FormAftercare'

const row = (over: Record<string, number | null>) => ({ total: 10, done: 0, approval: 0, failed: 0, waiting: 0, none: 0, ...over })
const data = (over: Partial<AftercareData> = {}): AftercareData => ({
  form: { id: 'f1', name: 'نموذج' }, range: { from: '2026-12-01', to: '2026-12-30' }, total: 10,
  steps: { assign: row({ done: 7, none: 3 }), notify: row({ done: 8, failed: 2 }), reach: row({ done: 4, approval: 5, waiting: 1 }) }, ...over,
})

describe('FormAftercare', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); fetchFormAftercare.mockReset() })

  it('states each step honestly and every number opens the list of exactly those people', async () => {
    fetchFormAftercare.mockResolvedValue(data())
    renderWithProviders(<FormAftercare formId="f1" />)

    const approval = await screen.findByTestId('aftercare-reach-approval')
    expect(approval).toHaveAttribute('href', '/leads?landing_form=f1&aftercare=reach.approval&date_from=2026-12-01&date_to=2026-12-30')
    expect(approval).toHaveTextContent('بانتظار اعتمادك')
    expect(approval).toHaveTextContent('5')
    expect(screen.getByTestId('aftercare-notify-failed')).toHaveTextContent('تعذّر')
    // A state with nobody in it is not drawn as a zero.
    expect(screen.queryByTestId('aftercare-assign-failed')).toBeNull()
  })

  it('shows a dash when nobody registered, never a zero', async () => {
    const none = { total: 0, done: null, approval: null, failed: null, waiting: null, none: null }
    fetchFormAftercare.mockResolvedValue(data({ total: 0, steps: { assign: none, notify: none, reach: none } }))
    renderWithProviders(<FormAftercare formId="f1" />)

    expect((await screen.findByTestId('aftercare-assign-empty')).textContent).toBe('—')
    expect(screen.queryByTestId('aftercare-assign-done')).toBeNull()
  })
})
