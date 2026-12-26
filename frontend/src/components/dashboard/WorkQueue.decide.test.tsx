import { screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import type { CommandCenterData } from '@/features/commandCenter'
import { WorkQueue } from './HomeBoard'

const command = {
  open_leads: 100,
  attention: [
    { key: 'unassigned', severity: 'warning', count: 30, href: '/leads?view=unassigned' },
    { key: 'stalled', severity: 'warning', count: 7, href: '/leads?view=stalled' },
  ],
  recommended: [],
  appointments_today: [],
  workload: [],
  target_minutes: 30,
} as unknown as CommandCenterData

describe('the home attention rows are decisions', () => {
  it('each row says what, why, who owns it and opens the list it counts', () => {
    renderWithProviders(<WorkQueue command={command} loading={false} isManager />)
    const card = screen.getByTestId('attention-unassigned')
    expect(card).toHaveTextContent('30')
    expect(screen.getByTestId('attention-unassigned-why')).toHaveTextContent('ما أحد مسؤول')
    expect(screen.getByTestId('attention-unassigned-owner')).toHaveTextContent('مدير المبيعات')
    expect(screen.getByTestId('attention-unassigned-action')).toHaveAttribute('href', '/leads?view=unassigned')
    // Stalled belongs to the rep who holds the lead, for a manager looking at it.
    expect(screen.getByTestId('attention-stalled-owner')).toHaveTextContent('المندوب المسؤول')
  })

  it('a rep is told it is theirs', () => {
    renderWithProviders(<WorkQueue command={command} loading={false} isManager={false} />)
    expect(screen.getByTestId('attention-stalled-owner')).toHaveTextContent('أنت')
  })
})
