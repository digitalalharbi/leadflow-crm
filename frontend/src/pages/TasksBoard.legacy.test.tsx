import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, within } from '@testing-library/react'
import { TasksBoardPage } from './TasksBoard'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'

// A workspace that has been used for months: lead rows with nothing filled in, very long names,
// and more than a thousand late calls. The board must stay readable and keep its counts honest.
const long = 'مشروع رواق للتطوير العقاري والاستثمار السكني والتجاري — المرحلة الثالثة من الأبراج الشمالية'
const bare = (id: string) => ({
  kind: 'follow_up', id, bucket: 'overdue', title: null, note: null, priority: null, due_at: null,
  lead: { id: `l${id}`, name: null, phone: null, whatsapp: null, temperature: null }, assignee: null,
})

describe('the tasks board on an old, large workspace', () => {
  beforeEach(() => vi.restoreAllMocks())

  it('shows 1,600+ late items as the true count while drawing only the page it was given', async () => {
    const items = Array.from({ length: 40 }, (_, i) => bare(String(i)))
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      counts: { overdue: 1643, today: 0, upcoming: 0 }, more: { overdue: true, today: false, upcoming: false }, items, load: null,
    } as never)
    renderWithProviders(<TasksBoardPage />)

    expect(await screen.findAllByTestId('board-card')).toHaveLength(40)
    const count = screen.getByTestId('count-overdue').textContent ?? ''
    expect(count.replace(/[,٬\s]/g, '').replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)))).toContain('1643')
    // A lane the server counted as empty is a known zero, not a dash; the dash is for a count not loaded yet.
    expect(screen.getByTestId('count-today')).toHaveTextContent('0')
  })

  it('draws a card for a lead with no name, phone or time without a zero or a raw null', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      counts: { overdue: 1, today: 0, upcoming: 0 }, more: { overdue: false, today: false, upcoming: false }, items: [bare('1')], load: null,
    } as never)
    renderWithProviders(<TasksBoardPage />)

    const card = (await screen.findAllByTestId('board-card'))[0]
    expect(card.textContent).not.toMatch(/null|undefined|NaN/)
    expect(within(card).getByTestId('board-done')).toBeInTheDocument()
  })

  it('keeps a very long lead name inside its card', async () => {
    const item = { ...bare('2'), title: long, lead: { id: 'l2', name: long, phone: '0551112222', whatsapp: null, temperature: 'hot' } }
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      counts: { overdue: 1, today: 0, upcoming: 0 }, more: { overdue: false, today: false, upcoming: false }, items: [item], load: null,
    } as never)
    renderWithProviders(<TasksBoardPage />)

    const card = (await screen.findAllByTestId('board-card'))[0]
    const clipped = Array.from(card.querySelectorAll('.truncate, [class*="line-clamp"]'))
    expect(clipped.length).toBeGreaterThan(0)
    expect(card.querySelector('[title]')).not.toBeNull()
  })
})
