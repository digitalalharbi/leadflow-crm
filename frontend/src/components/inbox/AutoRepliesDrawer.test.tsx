import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AutoRepliesDrawer } from './AutoRepliesDrawer'

const rule = (over = {}) => ({ enabled: false, template_id: null, template_name: null, ...over })
const settings = {
  respect_quiet_hours: true,
  rules: {
    first_reply: { whatsapp: rule(), email: rule() },
    out_of_hours: { whatsapp: rule(), email: rule() },
  },
  working_hours: { configured: false, days: null, start: null, end: null },
  quiet_hours: { enabled: false, start: '21:00', end: '08:00' },
  last_7_days: { sent: 4, waiting: null, stopped: null, skipped: 0 },
}

const save = vi.fn().mockResolvedValue(settings)
vi.mock('@/features/inbox', async (original) => ({
  ...(await original<typeof import('@/features/inbox')>()),
  fetchAutoReplies: vi.fn(() => Promise.resolve(settings)),
  saveAutoReplies: (...args: unknown[]) => save(...args),
}))
vi.mock('@/features/conversations', () => ({
  fetchMessageTemplates: vi.fn((_all: boolean, channel: string) => Promise.resolve({ templates: channel === 'whatsapp' ? [{ id: 'tpl-1', name: 'ترحيب' }] : [], variables: [] })),
}))

function mount() {
  return render(<QueryClientProvider client={new QueryClient()}><AutoRepliesDrawer onClose={() => {}} /></QueryClientProvider>)
}

describe('auto replies', () => {
  it('cannot be turned on before a message is chosen, and choosing one is a chip, not a list', async () => {
    mount()
    const sw = await screen.findByTestId('auto-first_reply-whatsapp-switch')
    expect(sw).toBeDisabled()
    expect(document.querySelector('select')).toBeNull()

    await userEvent.click(await screen.findByTestId('auto-first_reply-whatsapp-template-tpl-1'))
    await waitFor(() => expect(save).toHaveBeenCalledWith({ rules: { first_reply: { whatsapp: { template_id: 'tpl-1' } } } }))
  })

  it('says the out-of-hours reply needs working hours, and shows a dash where nothing happened', async () => {
    mount()
    expect(await screen.findByTestId('auto-needs-hours')).toBeTruthy()
    expect(screen.getByTestId('auto-last-sent')).toHaveTextContent('4')
    expect(screen.getByTestId('auto-last-waiting')).toHaveTextContent('—')
    // A measured zero is a number, not a dash.
    expect(screen.getByTestId('auto-last-skipped')).toHaveTextContent('0')
  })

  it('turns the quiet-hours courtesy on and off', async () => {
    mount()
    await userEvent.click(await screen.findByTestId('auto-quiet'))
    await waitFor(() => expect(save).toHaveBeenCalledWith({ respect_quiet_hours: false }))
  })
})
