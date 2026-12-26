import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, within } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { LeadListItem } from '@/types/api'
import { clearListPosition, readListPosition, saveListPosition } from '@/lib/listPosition'
import { LeadsTable } from './LeadsTable'

vi.mock('@/features/salesFlow', () => ({
  useSalesFlow: () => ({
    call: { href: 'tel:+966500000000', disabled: false, onClick: () => undefined },
    whatsapp: { href: null, internal: true, disabled: false, onOpened: () => undefined },
    outcome: { open: false, setOpen: () => undefined, save: () => undefined, pending: false, online: true },
  }),
}))

function lead(id: string, over: Partial<LeadListItem> = {}): LeadListItem {
  return {
    id, full_name: `عميل ${id}`, phone: '+966500000000', whatsapp: null, language: null, email: null, city: null,
    status: 'new', temperature: 'warm', score: 40, platform: 'meta', campaign_name: 'حملة', project: null, assignee: null,
    next_follow_up_at: null, ...over,
  } as LeadListItem
}

describe('LeadsTable', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    clearListPosition()
  })

  it('opens the lead from the row and from the name, and a tool or tick never opens it', () => {
    const onOpen = vi.fn()
    const onToggle = vi.fn()
    renderWithProviders(<LeadsTable leads={[lead('a'), lead('b')]} selected={[]} onToggle={onToggle} onOpen={onOpen} />)

    fireEvent.click(screen.getAllByTestId('lead-row')[0])
    expect(onOpen).toHaveBeenLastCalledWith('a')

    fireEvent.click(screen.getAllByTestId('lead-select')[1])
    expect(onToggle).toHaveBeenCalledWith('b')
    fireEvent.click(within(screen.getAllByTestId('lead-row-actions')[0]).getAllByRole('link')[0])
    expect(onOpen).toHaveBeenCalledTimes(1)
  })

  it('shows an absent owner, score and follow-up as a dash or a warning, never as 0', () => {
    renderWithProviders(<LeadsTable leads={[lead('a', { score: undefined as unknown as number, next_follow_up_at: null })]} selected={[]} onToggle={() => undefined} onOpen={() => undefined} />)

    expect(screen.getByTestId('lead-score')).toHaveTextContent('—')
    expect(screen.getByText('بدون مسؤول')).toBeInTheDocument()
  })

  it('keeps the server order: no column sorts in the browser', () => {
    renderWithProviders(<LeadsTable leads={[lead('z'), lead('a')]} selected={[]} onToggle={() => undefined} onOpen={() => undefined} />)

    expect(screen.queryByTestId('sort-name')).toBeNull()
    const ids = screen.getAllByTestId('lead-row').map((row) => within(row).getAllByRole('link')[0].getAttribute('href'))
    expect(ids).toEqual(['/leads/z', '/leads/a'])
  })
})

describe('list position', () => {
  beforeEach(() => clearListPosition())

  it('is remembered for half an hour and not longer', () => {
    saveListPosition({ filters: { page: 3, per_page: 25 }, search: 'سعد', scroll: 120, pageScroll: 0 })

    expect(readListPosition()?.filters.page).toBe(3)
    expect(readListPosition(Date.now() + 31 * 60 * 1000)).toBeNull()
  })
})
