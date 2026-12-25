import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { EmailGallery } from './EmailGallery'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

const api = vi.hoisted(() => ({ apiGet: vi.fn(), apiPost: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: api.apiGet, apiPost: api.apiPost }))

const entry = (key: string, language: 'ar' | 'en', installed: string | null = null) => ({
  key, layout: 'welcome', language, name: language === 'ar' ? 'معرض: ترحيب' : 'Gallery: Welcome', subject: 'Hello', body: 'Body',
  design: { accent: '#1D5E52', heading: 'Welcome', blocks: [{ type: 'divider' }] }, installed_id: installed,
})

beforeAll(async () => { await i18n.changeLanguage('en') })
beforeEach(() => {
  useAuth.setState({ user: { id: 'u', role: 'manager', permissions: ['leads.view', 'leads.create', 'automation.view'] } as unknown as User })
  api.apiGet.mockReset(); api.apiPost.mockReset()
  api.apiGet.mockResolvedValue({ layouts: ['welcome'], entries: [entry('gallery_welcome_ar', 'ar'), entry('gallery_welcome_en', 'en', 'u1')] })
  api.apiPost.mockResolvedValue({ installed: ['gallery_welcome_ar'] })
})

function mount() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><EmailGallery /></QueryClientProvider>)
}

describe('email gallery', () => {
  it('filters by language and adds one layout by its key', async () => {
    mount()

    expect(await screen.findByTestId('gallery-gallery_welcome_en')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('radio', { name: 'Arabic' }))
    await waitFor(() => expect(screen.queryByTestId('gallery-gallery_welcome_en')).toBeNull())

    fireEvent.click(screen.getByTestId('gallery-add'))
    await waitFor(() => expect(api.apiPost).toHaveBeenCalledWith('/message-templates/gallery/install', { keys: ['gallery_welcome_ar'] }))
  })

  it('marks a layout the workspace already holds instead of offering it again', async () => {
    mount()

    expect(await screen.findByTestId('gallery-installed')).toBeInTheDocument()
    expect(screen.getByTestId('gallery-add-all')).toHaveTextContent('1')
  })

  it('offers nothing to add to a person who may only read and preview', async () => {
    useAuth.setState({ user: { id: 'u', role: 'marketing_manager', permissions: ['leads.view', 'automation.view'] } as unknown as User })
    mount()

    expect(await screen.findByTestId('gallery-gallery_welcome_ar')).toBeInTheDocument()
    expect(screen.getByTestId('gallery-add-all')).toBeDisabled()
    expect(screen.getByTestId('gallery-add')).toBeDisabled()
  })
})
