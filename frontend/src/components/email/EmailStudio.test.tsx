import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { EmailStudio } from './EmailStudio'

const api = vi.hoisted(() => ({ apiGet: vi.fn(), apiPost: vi.fn(), apiPatch: vi.fn(), apiDelete: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: api.apiGet, apiPost: api.apiPost, apiPatch: api.apiPatch, apiDelete: api.apiDelete }))

const LONG = ('اسم قالب طويل جدا '.repeat(12)).trim()
const template = { id: 't1', name: LONG, subject: 'Hello', body: 'Hi , thanks', channel: 'email', is_active: true, design: { show_logo: true } }

beforeAll(async () => { await i18n.changeLanguage('en') })
beforeEach(() => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['projects.view', 'leads.view', 'leads.export', 'dashboard.view', 'analytics.view', 'automation.view'] } as unknown as User })
  Object.values(api).forEach((fn) => fn.mockReset())
  api.apiGet.mockResolvedValue({ templates: [template], variables: ['name', 'agent', 'company', 'project', 'facts', 'link'] })
  api.apiPost.mockImplementation(async (_url: string, body: { subject: string; body: string }) => ({
    subject: body.subject.replace('{{name}}', 'Sample'), html: `<p>${body.body.replace('{{name}}', 'Sample')}</p>`,
  }))
})

function mount() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><EmailStudio /></QueryClientProvider>)
}

describe('email studio editor', () => {
  it('inserts a variable at the cursor of the body', async () => {
    mount()
    const body = (await screen.findByTestId('email-template-body')) as HTMLTextAreaElement
    fireEvent.focus(body)
    body.setSelectionRange(3, 3)
    fireEvent.select(body)
    fireEvent.click(screen.getByText(/Lead.s name/))

    expect(body.value).toBe('Hi {{name}}, thanks')
  })

  it('inserts into the subject when that is the field being written', async () => {
    mount()
    const subject = (await screen.findByTestId('email-template-subject')) as HTMLInputElement
    fireEvent.focus(subject)
    fireEvent.click(screen.getByText(/Lead.s name/))

    expect(subject.value).toBe('Hello{{name}}')
  })

  it('shows the preview with the variable filled by the server renderer', async () => {
    mount()
    const body = (await screen.findByTestId('email-template-body')) as HTMLTextAreaElement
    fireEvent.change(body, { target: { value: 'Dear {{name}}' } })

    await waitFor(() => expect((screen.getByTestId('email-preview') as HTMLIFrameElement).getAttribute('srcdoc')).toContain('Dear Sample'), { timeout: 3000 })
  })

  it('warns about a token the server would remove, and not about a known one', async () => {
    mount()
    const body = (await screen.findByTestId('email-template-body')) as HTMLTextAreaElement
    expect(screen.queryByTestId('email-dropped')).toBeNull()

    fireEvent.change(body, { target: { value: 'Dear {{name}} {{nmae}}' } })
    expect(screen.getByTestId('email-dropped')).toHaveTextContent('{{nmae}}')
    expect(screen.getByTestId('email-dropped')).not.toHaveTextContent('{{name}}')
  })

  it('clips a long template name instead of stretching the list', async () => {
    mount()
    const item = await screen.findByTitle(LONG)

    expect(item.parentElement?.className).toMatch(/truncate/)
    expect(item.parentElement?.className).toMatch(/max-w-48/)
  })

  it('offers write and preview as two chips for a phone, with no dropdown', async () => {
    mount()
    await screen.findByTestId('email-template-body')

    expect(screen.getByTestId('email-pane').className).toMatch(/xl:hidden/)
    fireEvent.click(screen.getByTestId('email-pane-preview'))
    expect(screen.getByTestId('email-preview-subject').closest('[class*="hidden"]')).toBeNull()
    expect(document.querySelector('select')).toBeNull()
  })
})
