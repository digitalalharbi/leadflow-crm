import { fireEvent, screen } from '@testing-library/react'
import { useState } from 'react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { SettingsHome, groupCards, type HomeCard } from '@/components/settings/SettingsHome'
import { CapabilityMatrix } from './CapabilityMatrix'
import { SeenBoard } from './SeenBoard'

const RESOURCES = ['leads', 'revenue']
const ACTIONS = ['view', 'edit']

function Harness({ start }: { start: Record<string, string[]> }) {
  const [grants, setGrants] = useState(start)

  return (
    <>
      <CapabilityMatrix resources={RESOURCES} actions={ACTIONS} grants={grants} viewOnly={['revenue']} onChange={(r, next) => setGrants((p) => ({ ...p, [r]: next }))} />
      <SeenBoard resources={RESOURCES} held={new Set(Object.entries(grants).flatMap(([r, a]) => a.map((x) => `${r}.${x}`)))} />
    </>
  )
}

describe('CapabilityMatrix and SeenBoard', () => {
  it('a chip toggles and the preview follows it live', () => {
    renderWithProviders(<Harness start={{}} />)
    expect(screen.getByTestId('seen-board')).toHaveAttribute('data-seen', '')
    fireEvent.click(screen.getByTestId('grant-leads-view'))
    expect(screen.getByTestId('grant-leads-view')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByTestId('seen-board')).toHaveAttribute('data-seen', 'leads')
    fireEvent.click(screen.getByTestId('grant-leads-view'))
    expect(screen.getByTestId('seen-board')).toHaveAttribute('data-seen', '')
  })

  it('the area switch turns every allowed action on, and a view-only area stays view-only', () => {
    renderWithProviders(<Harness start={{}} />)
    fireEvent.click(screen.getByTestId('grant-all-revenue'))
    expect(screen.getByTestId('grant-revenue-view')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByTestId('grant-revenue-edit')).toBeDisabled()
    expect(screen.getByTestId('grant-revenue-edit')).toHaveAttribute('aria-checked', 'false')
    fireEvent.click(screen.getByTestId('grant-all-leads'))
    expect(screen.getByTestId('grant-leads-edit')).toHaveAttribute('aria-checked', 'true')
  })

  it('read-only draws the chips disabled and no area switch', () => {
    renderWithProviders(<CapabilityMatrix resources={RESOURCES} actions={ACTIONS} grants={{ leads: ['view'] }} readOnly cellPrefix="finance" />)
    expect(screen.getByTestId('grant-leads-view')).toBeDisabled()
    expect(screen.queryByTestId('grant-all-leads')).toBeNull()
    expect(screen.getByTestId('cell-finance-leads')).toHaveAttribute('data-actions', 'view')
    expect(screen.getByTestId('cell-finance-revenue')).toHaveAttribute('data-actions', '')
  })
})

describe('SettingsHome', () => {
  const card = (key: string, onOpen = vi.fn(), group?: HomeCard['group']): HomeCard => ({ key, icon: <i />, title: key, status: { label: '—', tone: 'neutral' }, line: '—', onOpen, testId: `settings-tab-${key}`, group })

  it('draws one card per area with a dash for what is not known, and opens with one press on the card', () => {
    const open = vi.fn()
    renderWithProviders(<SettingsHome cards={[card('general', open), card('privacy')]} />)
    expect(screen.getByTestId('settings-card-general')).toHaveTextContent('—')
    fireEvent.click(screen.getByTestId('settings-tab-general'))
    expect(open).toHaveBeenCalledTimes(1)
    expect(screen.queryByTestId('settings-tab-delivery')).toBeNull()
  })

  it('puts cards in their clusters in a fixed order and draws no empty cluster', () => {
    const grouped = groupCards([card('subscription', vi.fn(), 'account'), card('alerts', vi.fn(), 'messaging'), card('general'), card('privacy', vi.fn(), 'workspace')])
    expect(grouped.map((g) => g.group)).toEqual(['workspace', 'messaging', 'account'])
    expect(grouped[0].cards.map((c) => c.key)).toEqual(['general', 'privacy'])
    renderWithProviders(<SettingsHome cards={[card('general'), card('subscription', vi.fn(), 'account')]} />)
    expect(screen.getByTestId('settings-group-workspace')).toContainElement(screen.getByTestId('settings-card-general'))
    expect(screen.queryByTestId('settings-group-leads')).toBeNull()
  })
})
