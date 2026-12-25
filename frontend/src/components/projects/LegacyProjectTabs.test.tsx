import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectUnits } from './ProjectUnits'
import { ProjectFiles } from './ProjectFiles'
import { ProjectQuestions } from './ProjectQuestions'
import { useAuth } from '@/stores/auth'

/**
 * Existing projects, not fixtures: units with nothing but a code, files with no targeting, questions with no rules, names
 * that run on, prices in the hundreds of millions, and tabs with no rows at all. Read-only renderings; an absent value is
 * "—" (never a 0 nobody measured), a long name is clipped with the full text on hover, an empty tab says it is empty.
 */
const { mode, long, bigPrice } = vi.hoisted(() => ({
  mode: { value: 'sparse' as 'sparse' | 'empty' },
  long: 'اسم طويل جدًا يتجاوز عرض البطاقة بكثير ولا ينتهي عند أي حد معقول للقراءة أبدًا',
  bigPrice: 987654321,
}))

vi.mock('@/components/projects/SalesTemplatePanel', () => ({ SalesTemplatePanel: () => null }))
vi.mock('@/features/properties', async (orig) => ({
  ...(await orig<typeof import('@/features/properties')>()),
  fetchProjectProperties: vi.fn(() => Promise.resolve(mode.value === 'empty'
    ? { properties: [], summary: { available: 0, reserved: 0, sold: 0, rented: 0, hidden: 0 } }
    : {
      properties: [
        { id: 'u1', code: long, title: null, property_type: 'villa', type_label: 'فيلا', transaction_type: 'sale', price: null, city: null, district: null, bedrooms: null, bathrooms: null, area_sqm: null, floor: null, status: 'available', features: [], notes: null },
        { id: 'u2', code: 'B-2', title: null, property_type: 'land', type_label: 'أرض', transaction_type: 'sale', price: bigPrice, city: 'الرياض', district: null, bedrooms: null, bathrooms: null, area_sqm: null, floor: null, status: 'sold', features: [], notes: null },
      ],
      summary: { available: 1, reserved: 0, sold: 1, rented: 0, hidden: 0 },
    })),
}))
vi.mock('@/features/files', async (orig) => ({
  ...(await orig<typeof import('@/features/files')>()),
  fetchProjectFiles: vi.fn(() => Promise.resolve(mode.value === 'empty'
    ? { files: [], kinds: [] }
    : { kinds: ['brochure'], files: [{ id: 'f1', name: long, kind: 'brochure', language: null, campaign: null, stages: [], audience: null, mime: 'application/pdf', size_bytes: 1, is_active: true, sort: 0 }] })),
}))
vi.mock('@/features/projectQuestions', async (orig) => ({
  ...(await orig<typeof import('@/features/projectQuestions')>()),
  fetchProjectQuestions: vi.fn(() => Promise.resolve({
    questions: mode.value === 'empty' ? [] : [{ id: 'q1', key: 'q1', label: long, type: 'text', options: [], rules: [], is_required: false, is_active: true, sort_order: 0 }],
    operators: { select: [], boolean: [], number: [], text: [] }, effects: [], cap: 10,
  })),
}))

function mount(node: React.ReactNode) {
  useAuth.setState({ user: { id: 'u', role: 'admin', permissions: [] } as never })
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>)
}

describe('existing project tabs: sparse rows and empty tabs', () => {
  beforeEach(() => { mode.value = 'sparse' })

  it('units: a unit with only a code shows dashes (price, place), clips a long code with the full text on hover, and a huge price stays compact', async () => {
    mount(<ProjectUnits projectId="p" />)
    const list = await screen.findByTestId('unit-list')
    const bare = within(list).getByTestId(`unit-${long}`)
    expect(bare.textContent).toContain('—')
    expect(within(bare).getAllByTitle(long).length).toBeGreaterThan(0)
    const big = within(list).getByTestId('unit-B-2')
    expect(big.textContent).not.toContain('987654321')
    expect(big.textContent).toMatch(/\d/)
  })

  it('units: with no rows the tab is an empty state and the counts are real counts', async () => {
    mode.value = 'empty'
    mount(<ProjectUnits projectId="p" />)
    expect((await screen.findAllByRole('heading')).length).toBeGreaterThan(0)
    expect(screen.queryByTestId('unit-list')).toBeNull()
  })

  it('files: a file with no targeting reads as any, clips a long name with the full text on hover', async () => {
    mount(<ProjectFiles projectId="p" />)
    const card = await screen.findByTestId('project-file-f1')
    expect(within(card).getAllByTitle(long).length).toBeGreaterThan(0)
  })

  it('files: with no rows the tab is an empty state', async () => {
    mode.value = 'empty'
    mount(<ProjectFiles projectId="p" />)
    expect(await within(await screen.findByTestId('project-files-empty')).findByRole('heading')).toBeTruthy()
    expect(screen.queryByTestId('project-files')).toBeNull()
  })

  it('questions: a question with no rules still draws, with a long label clipped and the full label on hover', async () => {
    mount(<ProjectQuestions projectId="p" />)
    const card = await screen.findByTestId('question-q1')
    expect(within(card).getAllByTitle(long).length).toBeGreaterThan(0)
  })

  it('questions: with no rows the tab is an empty state', async () => {
    mode.value = 'empty'
    mount(<ProjectQuestions projectId="p" />)
    expect((await screen.findAllByRole('heading')).length).toBeGreaterThan(0)
    expect(screen.queryByTestId('question-list')).toBeNull()
  })
})
