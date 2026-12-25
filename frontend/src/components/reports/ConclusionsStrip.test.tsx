import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ConclusionsStrip } from './ConclusionsStrip'

const state = vi.hoisted(() => ({ data: {} as Record<string, unknown> }))
vi.mock('@/features/reportBoards', () => ({ useReportBoards: () => ({ isLoading: false, isError: false, data: state.data }) }))

describe('conclusions strip', () => {
  it('words findings from the catalogue and shows a dash when the server found none', async () => {
    await i18n.changeLanguage('ar')
    state.data = { insights: [], recommendations: [] }
    const { unmount } = renderWithProviders(<ConclusionsStrip filters={{}} />)
    expect(screen.getByTestId('report-conclusions-empty').textContent).toBe('—')
    unmount()
  })

  it('draws nothing when both sections are withheld from the person', async () => {
    state.data = { withheld: ['insights', 'recommendations'] }
    const { container } = renderWithProviders(<ConclusionsStrip filters={{}} />)
    expect(container.querySelector('[data-testid="report-conclusions"]')).toBeNull()
  })
})
