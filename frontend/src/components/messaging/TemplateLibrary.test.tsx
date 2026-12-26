import { beforeAll, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { fillParts, variablesIn } from '@/features/messaging'
import { TemplateLibrary } from './TemplateLibrary'

vi.mock('@/features/messaging', async (original) => ({
  ...(await original<typeof import('@/features/messaging')>()),
  fetchLibrary: vi.fn(() => Promise.resolve({
    entries: [
      { key: 'welcome_wa', name: 'مكتبة: ترحيب', channel: 'whatsapp', stage: 'welcome', body: 'هلا {{name}}، مشروع {{project}} في {{city|مدينتك}}', subject: null, design: null, installed_id: null },
      { key: 'welcome_mail', name: 'مكتبة: بريد', channel: 'email', stage: 'welcome', body: 'تفاصيل {{project}}', subject: 'أهلاً {{name}}', design: { heading: 'عرض {{company}}' }, installed_id: null },
    ],
  })),
}))
vi.mock('@/features/leads', () => ({
  fetchLeads: vi.fn(() => Promise.resolve({ data: [{ id: 'l1', full_name: 'سلمان القحطاني', city: 'جدة', project: { id: 'p1', name: 'برج الواحة' } }], meta: undefined })),
}))

beforeAll(async () => { await i18n.changeLanguage('ar') })

describe('variable preview helpers', () => {
  it('lists only the variables the messages use, and marks which words were filled in', () => {
    expect(variablesIn(['هلا {{name}} {{ project | x }}', null, 'لا شيء {{unknown}}'])).toEqual(['name', 'project'])

    const parts = fillParts('هلا {{name}}، في {{city|مدينتك}}.', { name: 'سارة', city: '' })
    expect(parts.map((p) => p.text).join('')).toBe('هلا سارة، في مدينتك.')
    expect(parts.filter((p) => p.variable).map((p) => p.variable)).toEqual(['name', 'city'])
  })
})

describe('library live variable preview', () => {
  it('re-reads every row as a variable is typed, and a real lead fills the values in one tap', async () => {
    render(<QueryClientProvider client={new QueryClient()}><TemplateLibrary /></QueryClientProvider>)

    const card = await screen.findByTestId('library-welcome_wa')
    expect(card).toHaveTextContent('هلا خالد، مشروع أبراج النخيل في الرياض')
    // A row is one line; its full preview opens in a sheet.
    await userEvent.click(card.querySelector('button') as HTMLElement)
    expect((await screen.findByTestId('library-sheet')).querySelectorAll('mark').length).toBe(3)
    await userEvent.keyboard('{Escape}')

    // The values bar is closed until asked for.
    expect(screen.queryByTestId('variable-bar')).toBeNull()
    await userEvent.click(screen.getByTestId('library-variables-toggle'))
    const name = screen.getByTestId('variable-name')
    await userEvent.clear(name)
    await userEvent.type(name, 'منى')
    await waitFor(() => expect(screen.getByTestId('library-welcome_wa')).toHaveTextContent('هلا منى'))
    // The email card reads the same values, in its subject and its body.
    expect(screen.getByTestId('library-welcome_mail')).toHaveTextContent('أهلاً منى')

    await userEvent.click(await screen.findByTestId('variable-lead-l1'))
    await waitFor(() => expect(screen.getByTestId('library-welcome_wa')).toHaveTextContent('هلا سلمان، مشروع برج الواحة في جدة'))

    await userEvent.click(screen.getByTestId('variable-reset'))
    await waitFor(() => expect(screen.getByTestId('library-welcome_wa')).toHaveTextContent('هلا خالد'))
  })
})
