import { beforeAll, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { Conversation } from './Conversation'
import type { Lead } from '@/types/api'

const send = vi.fn().mockResolvedValue({ message: { id: 'm9', status: 'pending' } })
const cancel = vi.fn().mockResolvedValue({})
const future = new Date(Date.now() + 3 * 3600_000).toISOString()

vi.mock('@/features/conversations', () => ({
  fetchWhatsappCapability: vi.fn(() => Promise.resolve({ can_send: true, mode: 'live' })),
  fetchMessageTemplates: vi.fn(() => Promise.resolve({ templates: [], variables: [] })),
  fetchLeadMessages: vi.fn(() => Promise.resolve({
    data: [{ id: 'm0', direction: 'outbound', channel: 'whatsapp', body: 'أهلًا بك', status: 'sent', automated: true, scheduled_for: null, created_at: new Date().toISOString() }, { id: 'm1', direction: 'outbound', channel: 'whatsapp', body: 'نكلمك لاحقًا', status: 'pending', scheduled_for: future, created_at: new Date().toISOString() }],
    meta: undefined,
  })),
  previewTemplate: vi.fn(),
  sendLeadMessage: (...args: unknown[]) => send(...args),
  cancelScheduledWhatsapp: (...args: unknown[]) => cancel(...args),
  setWhatsappOptOut: vi.fn(),
}))
vi.mock('@/components/ai/DraftReplyButton', () => ({ DraftReplyButton: () => null }))

beforeAll(async () => { await i18n.changeLanguage('ar') })

const lead = { id: 'l1', whatsapp: '966551234567', whatsapp_opt_out_at: null } as unknown as Lead

describe('scheduled WhatsApp', () => {
  it('schedules with a time chip, shows what is waiting, and takes it back', async () => {
    render(<QueryClientProvider client={new QueryClient()}><Conversation lead={lead} /></QueryClientProvider>)

    await userEvent.type(await screen.findByTestId('message-input'), 'تذكير')
    await userEvent.click(screen.getByTestId('whatsapp-when-chips-hour'))
    expect(document.querySelector('select')).toBeNull()
    await userEvent.click(screen.getByTestId('send-message'))

    await waitFor(() => expect(send).toHaveBeenCalledWith('l1', expect.objectContaining({ body: 'تذكير', scheduled_for: expect.any(String) })))

    // Sent now means no time at all.
    send.mockClear()
    await userEvent.type(screen.getByTestId('message-input'), 'مرحبا')
    await userEvent.click(screen.getByTestId('send-message'))
    await waitFor(() => expect(send).toHaveBeenCalled())
    expect(send.mock.calls[0][1].scheduled_for).toBeUndefined()

    expect(await screen.findByTestId('message-automated')).toBeTruthy()
    expect(await screen.findByTestId('message-scheduled')).toBeTruthy()
    await userEvent.click(screen.getByTestId('cancel-scheduled'))
    await waitFor(() => expect(cancel).toHaveBeenCalledWith('l1', 'm1'))
  }, 30_000)
})
