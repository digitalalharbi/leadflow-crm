import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { RecommendationCards } from './RecommendationCards'

vi.mock('@/features/recommendations', () => ({
  useRecommendations: () => ({
    data: { days: 30, items: [
      { key: 'a', kind: 'recommendation', severity: 'critical', values: {}, link: '/campaigns' },
      { key: 'b', kind: 'insight', severity: 'info', values: {}, link: null },
    ] },
  }),
}))
vi.mock('@/lib/findings', () => ({ findingText: (_t: unknown, part: string) => `${part}-text` }))

describe('Recommendation cards (what it means, then what to do)', () => {
  it('one card per finding with the impact, the decision, and the link only where there is a place to go', () => {
    render(<MemoryRouter><RecommendationCards /></MemoryRouter>)
    const list = screen.getByTestId('recommendation-list')
    expect(list.querySelectorAll('[data-testid^="rec-"][data-severity]')).toHaveLength(2)
    const a = screen.getByTestId('rec-a')
    expect(a.getAttribute('data-severity')).toBe('critical')
    expect(a.getAttribute('data-tone')).toBe('bad')
    expect(within(a).getByTestId('rec-impact').textContent).toBe('impact-text')
    expect(within(a).getByTestId('rec-action').textContent).toBe('action-text')
    expect(within(a).getByTestId('rec-link').getAttribute('href')).toBe('/campaigns')
    expect(within(screen.getByTestId('rec-b')).queryByTestId('rec-link')).toBeNull()
  })
})
