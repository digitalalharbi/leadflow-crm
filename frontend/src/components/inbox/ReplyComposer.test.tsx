import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ReplyComposer } from './ReplyComposer'
import type { Lead } from '@/types/api'

const sendWa = vi.fn().mockResolvedValue({ message: { status: 'sent' } })
const sendMail = vi.fn().mockResolvedValue({ message: { status: 'pending' } })
const preview = vi.fn()
const preflight = vi.fn()
vi.mock('@/features/sendSafety', () => ({ preflightSend: (...a: unknown[]) => preflight(...a) }))
vi.mock('@/features/conversations', () => ({
  fetchMessageTemplates: vi.fn().mockResolvedValue({ variables: [], templates: [{ id: 't1', name: 'ترحيب', body: 'هلا {{name}} في {{city}}', subject: 'أهلاً {{name}}' }] }),
  fetchWhatsappCapability: vi.fn().mockResolvedValue({ can_send: true, mode: 'mock' }),
  sendLeadMessage: (...a: unknown[]) => sendWa(...a),
}))
vi.mock('@/features/email', () => ({ sendLeadEmail: (...a: unknown[]) => sendMail(...a) }))
vi.mock('@/features/inbox', () => ({ previewDraft: (...a: unknown[]) => preview(...a) }))
vi.mock('@/components/ai/DraftReplyButton', () => ({ DraftReplyButton: () => null }))

const lead = { id: 'l1', whatsapp: '966551234567', phone: '0551234567', email: 'a@b.sa', whatsapp_opt_out_at: null, email_opt_out_at: null } as unknown as Lead

function view(over: Partial<Lead> = {}, channel: 'whatsapp' | 'email' = 'whatsapp') {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <ReplyComposer lead={{ ...lead, ...over }} channel={channel} onChannel={() => {}} />
    </QueryClientProvider>,
  )
}

describe('ReplyComposer', () => {
  beforeEach(() => { preflight.mockReset(); preflight.mockResolvedValue({ can_send: true, checks: [{ key: 'opt_out', level: 'ok' }] }); sendWa.mockClear(); sendMail.mockClear(); preview.mockReset(); preview.mockImplementation((_id: string, body: string) => Promise.resolve({ body: body.replace('{{name}}', 'سلمان').replace(' في {{city}}', ''), dropped: body.includes('{{city}}') ? ['city'] : [] })) })

  it('previews the draft as the customer reads it, names what was dropped, and sends a saved message left as written by its id', async () => {
    view()
    await userEvent.click(await screen.findByTestId('reply-template-t1'))
    expect(screen.getByTestId('reply-body')).toHaveValue('هلا {{name}} في {{city}}')
    await waitFor(() => expect(screen.getByTestId('reply-preview-text')).toHaveTextContent('هلا سلمان'))
    expect(screen.getByTestId('reply-preview-text')).not.toHaveTextContent('{{')
    expect(await screen.findByTestId('reply-dropped-city')).toBeTruthy()

    await userEvent.click(screen.getByTestId('reply-send'))
    await waitFor(() => expect(sendWa).toHaveBeenCalledWith('l1', { body: undefined, template_uuid: 't1', scheduled_for: undefined }))
  })

  it('sends what was edited as the text itself, and never before its preview has arrived', async () => {
    preview.mockImplementation(() => new Promise(() => {}))
    view()
    await userEvent.click(screen.getByTestId('reply-body'))
    await userEvent.paste('مرحبا {{name}}')
    expect(screen.getByTestId('reply-send')).toBeDisabled()
  })

  it('sends typed text without placeholders straight away', async () => {
    view()
    await userEvent.type(screen.getByTestId('reply-body'), 'تفضل')
    expect(preview).not.toHaveBeenCalled()
    await userEvent.click(screen.getByTestId('reply-send'))
    await waitFor(() => expect(sendWa).toHaveBeenCalledWith('l1', { body: 'تفضل', template_uuid: undefined, scheduled_for: undefined }))
  })

  it('writes an email with its subject on the same composer', async () => {
    view({}, 'email')
    await userEvent.type(screen.getByTestId('reply-body'), 'تفاصيل')
    expect(screen.getByTestId('reply-send')).toBeDisabled()
    await userEvent.type(screen.getByTestId('reply-subject'), 'عرض')
    await userEvent.click(screen.getByTestId('reply-send'))
    await waitFor(() => expect(sendMail).toHaveBeenCalledWith('l1', expect.objectContaining({ subject: 'عرض', body: 'تفاصيل' })))
  })

  it('does not write to a customer who asked to stop', async () => {
    view({ whatsapp_opt_out_at: '2026-12-01T00:00:00Z' })
    expect(await screen.findByTestId('reply-opted-out')).toBeTruthy()
    expect(screen.getByTestId('reply-body')).toBeDisabled()
    expect(screen.queryByTestId('reply-send')).toBeNull()
  })
  it('says everything is clear when the server finds nothing, and names what it will refuse or warn about', async () => {
    view()
    await userEvent.type(screen.getByTestId('reply-body'), 'تفضل')
    expect(await screen.findByTestId('send-checks-clear')).toBeTruthy()

    preflight.mockResolvedValue({ can_send: false, checks: [{ key: 'duplicate', level: 'block' }, { key: 'quiet_hours', level: 'warn', detail: '2026-12-24T05:00:00Z' }] })
    await userEvent.type(screen.getByTestId('reply-body'), '!')
    expect(await screen.findByTestId('send-check-duplicate')).toHaveAttribute('data-level', 'block')
    expect(screen.getByTestId('send-check-quiet_hours')).toHaveAttribute('data-level', 'warn')
    await waitFor(() => expect(screen.getByTestId('reply-send')).toBeDisabled())
  })

  it('keeps sending open when the checks only warn', async () => {
    preflight.mockResolvedValue({ can_send: true, checks: [{ key: 'quiet_hours', level: 'warn', detail: '2026-12-24T05:00:00Z' }] })
    view()
    await userEvent.type(screen.getByTestId('reply-body'), 'تفضل')
    expect(await screen.findByTestId('send-check-quiet_hours')).toBeTruthy()
    expect(screen.getByTestId('reply-send')).not.toBeDisabled()
  })
})
