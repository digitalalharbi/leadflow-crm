import { describe, expect, it, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LeadFiltersBar } from './LeadFilters'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', () => ({
  fetchLeadTags: vi.fn().mockResolvedValue({ tags: [] }),
  fetchLeadCustomFields: vi.fn().mockResolvedValue({
    fields: [
      { key: 'budget_band', label: 'الميزانية', type: 'select', options: ['منخفضة', 'عالية'] },
      { key: 'is_vip', label: 'مميز', type: 'boolean', options: [] },
      { key: 'notes', label: 'ملاحظات', type: 'text', options: [] },
    ],
  }),
}))

function setup(onChange = vi.fn(), cf?: Record<string, string[]>) {
  renderWithProviders(
    <LeadFiltersBar filters={{ page: 1, per_page: 25, cf }} onChange={onChange} onReset={vi.fn()} projects={[]} users={[]} showAssignee={false} search="" onSearchChange={vi.fn()} />,
  )

  return onChange
}

describe('LeadFiltersBar custom fields', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
  })

  it('offers the workspace choice and yes/no fields as chips, and none for free text', async () => {
    const user = userEvent.setup()
    const onChange = setup()

    await user.click(screen.getByTestId('toggle-filters'))
    expect(await screen.findByTestId('filter-cf-budget_band')).toBeInTheDocument()
    expect(screen.getByTestId('filter-cf-is_vip')).toBeInTheDocument()
    expect(screen.queryByTestId('filter-cf-notes')).toBeNull()

    await user.click(screen.getByTestId('filter-cf-budget_band-عالية'))
    expect(onChange).toHaveBeenCalledWith({ cf: { budget_band: ['عالية'] } })
  })

  it('shows the chosen answer as a removable chip', async () => {
    const user = userEvent.setup()
    const onChange = setup(vi.fn(), { is_vip: ['1'] })

    const chip = await screen.findByTestId('chip-cf-is_vip')
    expect(chip).toHaveTextContent('مميز')
    await user.click(chip)
    expect(onChange).toHaveBeenCalledWith({ cf: undefined })
  })
})
