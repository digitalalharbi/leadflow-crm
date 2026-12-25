import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { InsightStrip } from './InsightStrip'

vi.mock('@/lib/api', () => ({ apiGet: vi.fn(async () => ({ insights: [{ key: 'leads_this_month', tone: 'neutral', values: { count: 39 } }, { key: 'biggest_leak', tone: 'warn', values: { from: 'contacted', to: 'replied', lost: 63 } }] })) }))

describe('insight strip', () => {
  it('is one frame of figures, with the leak as a positive share and no card per figure', async () => {
    await i18n.changeLanguage('ar')
    renderWithProviders(<InsightStrip />)
    expect((await screen.findByTestId('metric-biggest_leak')).textContent).toContain('63%')
    expect(screen.getByTestId('metric-biggest_leak').textContent).not.toContain('−')
    expect(screen.getByTestId('metric-leads_this_month').textContent).toContain('39')
    expect(screen.getAllByTestId('insight-strip')).toHaveLength(1)
  })
})
