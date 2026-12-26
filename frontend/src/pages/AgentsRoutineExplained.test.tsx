import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { Bubble } from './Agents'

const msg = (data: object | null) => ({ role: 'agent' as const, agent: 'sales' as const, content: 'عميل حار واحد بلا مندوب.', data: data as never, at: null })

describe('a routine run explained by a model', () => {
  it('shows its confidence and a link to the list behind each number', () => {
    renderWithProviders(<Bubble message={msg({ explained: true, confidence: 'low', sources: [{ rule: 'hot_unassigned', count: 3, list: '/leads?view=hot_unassigned' }, { rule: 'lead_quality', count: 0, list: null }] })} tools={[]} />)

    expect(screen.getByTestId('routine-explained-confidence')).toBeTruthy()
    expect(screen.getByTestId('routine-source-hot_unassigned').getAttribute('href')).toBe('/leads?view=hot_unassigned')
    expect(screen.queryByTestId('routine-source-lead_quality')).toBeNull()
  })

  it('a plain rules message carries no explanation row', () => {
    renderWithProviders(<Bubble message={msg(null)} tools={[]} />)

    expect(screen.queryByTestId('routine-explained')).toBeNull()
  })
})
