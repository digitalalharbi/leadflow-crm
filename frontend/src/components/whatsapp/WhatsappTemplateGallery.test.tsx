import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { WhatsappTemplateGallery } from './WhatsappTemplateGallery'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: (...a: unknown[]) => get(...a), apiPost: vi.fn() }))
vi.mock('@/components/messaging/TemplateLibrary', () => ({ TemplateLibrary: ({ only }: { only?: string }) => <div data-testid="stub-library" data-only={only} /> }))

const tpl = (id: string, extra = {}) => ({ id, name: `قالب ${id}`, body: 'أهلًا {{name}}', channel: 'whatsapp', is_active: true, sort_order: 0, meta_template_name: null, meta_language: null, meta_parameters: [], can_start_conversation: false, purpose: null, project_id: null, project_name: null, approval_status: 'approved', ...extra })

function mount() {
  return render(<QueryClientProvider client={new QueryClient()}><WhatsappTemplateGallery /></QueryClientProvider>)
}

describe('WhatsappTemplateGallery', () => {
  it('draws each template as a phone with the provider approval state, and the WhatsApp-only library under it', async () => {
    get.mockResolvedValue({ templates: [tpl('a'), tpl('b', { approval_status: 'pending', is_active: false })], variables: [] })
    mount()
    expect(await screen.findAllByTestId('wa-gallery-card')).toHaveLength(2)
    const states = screen.getAllByTestId('wa-gallery-status')
    expect(states[0]).toHaveTextContent('معتمد')
    expect(states[1]).toHaveTextContent('قيد المراجعة')
    expect(screen.getByTestId('stub-library')).toHaveAttribute('data-only', 'whatsapp')
  })

  it('says there is nothing yet instead of drawing an empty grid', async () => {
    get.mockResolvedValue({ templates: [], variables: [] })
    mount()
    expect(await screen.findByTestId('wa-gallery-empty')).toBeInTheDocument()
    expect(screen.queryByTestId('wa-gallery-grid')).toBeNull()
  })
})
