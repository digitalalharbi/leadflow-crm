import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { ApiError } from '@/lib/api'
import { ChannelStateStrip } from './ChannelStateStrip'
import { WhatsappTemplatesPanel } from './WhatsappTemplatesPanel'
import { WhatsappReviewQueue } from './WhatsappReviewQueue'

const api = vi.hoisted(() => ({
  fetchProviderTemplates: vi.fn(),
  validateTemplate: vi.fn(),
  fetchMessageTemplates: vi.fn(),
  updateMessageTemplate: vi.fn(),
  fetchWhatsappReviews: vi.fn(),
  resolveWhatsappReview: vi.fn(),
}))
vi.mock('@/features/conversations', () => api)
vi.mock('@/features/leads', () => ({
  projectListQuery: { queryKey: ['projects', 'list'], queryFn: () => Promise.resolve([{ id: 'p1', name: 'مشروع الأول' }]) },
}))

beforeAll(async () => { await i18n.changeLanguage('ar') })
beforeEach(() => { Object.values(api).forEach((f) => f.mockReset()) })

const wrap = (ui: React.ReactElement) => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{ui}</QueryClientProvider>)

const local = (over = {}) => ({ templates: [{ id: 'm1', name: 'ترحيب', meta_template_name: 'welcome_ar', approval_status: 'approved', is_active: true, project_id: null, ...over }] })

describe('ChannelStateStrip', () => {
  it.each([
    ['not_configured', 'غير مهيأة'], ['awaiting_approval', 'تنتظر اعتماد'], ['connection_tested', 'اتصال مختبر'],
    ['ready_to_send', 'جاهزة للإرسال'], ['receive_tested', 'استقبال مختبر'],
  ] as const)('marks %s as the current step', (state, label) => {
    render(<ChannelStateStrip state={state} last4="abcd" hasToken />)
    expect(screen.getByTestId(`wa-step-${state}`)).toHaveAttribute('aria-current', 'step')
    expect(screen.getByTestId(`wa-step-${state}`)).toHaveTextContent(label)
    expect(screen.queryByTestId('wa-step-failed')).toBeNull()
  })

  it('shows failure instead of a step, and only the last four of the token', () => {
    render(<ChannelStateStrip state="failed" last4="9f3a" hasToken />)
    expect(screen.getByTestId('wa-step-failed')).toHaveTextContent('تعطلت')
    expect(document.querySelector('[aria-current="step"]')).toBe(screen.getByTestId('wa-step-failed'))
    expect(screen.getByTestId('wa-token-trace')).toHaveTextContent('••••9f3a')
  })

  it('says there is no token rather than inventing a trace', () => {
    render(<ChannelStateStrip state="not_configured" last4={null} hasToken={false} />)
    expect(screen.getByTestId('wa-token-trace')).toHaveTextContent('بدون توكن')
  })
})

describe('WhatsappTemplatesPanel', () => {
  it('lists provider templates with a state chip each, checks one, and uses no select', async () => {
    api.fetchProviderTemplates.mockResolvedValue({ ok: true, detail: null, templates: [
      { name: 'welcome_ar', language: 'ar', status: 'APPROVED', message_uuid: 'm1', validation: 'validated', approval_status: 'approved' },
      { name: 'promo', language: 'en', message_uuid: null, validation: null, approval_status: null },
      { name: 'bad', language: 'ar', message_uuid: 'm2', validation: 'invalid', approval_status: 'draft' },
      { name: 'maybe', language: 'ar', message_uuid: 'm3', validation: 'unproven', approval_status: 'draft' },
    ] })
    api.fetchMessageTemplates.mockResolvedValue(local())
    api.validateTemplate.mockResolvedValue({ validation: 'validated', proven: true, detail: 'ok' })
    wrap(<WhatsappTemplatesPanel />)

    const rows = await screen.findAllByTestId('wa-tpl-row')
    expect(rows).toHaveLength(4)
    expect(within(rows[0]).getByTestId('wa-tpl-validation')).toHaveTextContent('موثق')
    expect(within(rows[1]).getByTestId('wa-tpl-unregistered')).toBeInTheDocument()
    expect(within(rows[1]).queryByTestId('wa-tpl-check')).toBeNull()
    expect(within(rows[2]).getByTestId('wa-tpl-validation')).toHaveTextContent('مرفوض')
    expect(within(rows[3]).getByTestId('wa-tpl-validation')).toHaveTextContent('غير مثبت')
    expect(document.querySelector('select')).toBeNull()

    await userEvent.click(within(rows[3]).getByTestId('wa-tpl-check'))
    await waitFor(() => expect(api.validateTemplate).toHaveBeenCalledWith('m3'))
  })

  it('chooses one approved template per project, moving it off the previous one', async () => {
    api.fetchProviderTemplates.mockResolvedValue({ ok: true, detail: null, templates: [] })
    api.fetchMessageTemplates.mockResolvedValue({ templates: [
      { id: 'm1', name: 'ترحيب', meta_template_name: 'a', approval_status: 'approved', is_active: true, project_id: 'p1' },
      { id: 'm2', name: 'متابعة', meta_template_name: 'b', approval_status: 'approved', is_active: true, project_id: null },
      { id: 'm3', name: 'مسودة', meta_template_name: 'c', approval_status: 'draft', is_active: true, project_id: null },
    ] })
    api.updateMessageTemplate.mockResolvedValue({})
    wrap(<WhatsappTemplatesPanel />)

    expect(await screen.findByTestId('wa-tpl-empty')).toBeInTheDocument()
    expect(await screen.findByTestId('wa-tpl-pick-p1-m1')).toHaveAttribute('aria-checked', 'true')
    expect(screen.queryByTestId('wa-tpl-pick-p1-m3')).toBeNull()
    await userEvent.click(screen.getByTestId('wa-tpl-pick-p1-m2'))
    await waitFor(() => expect(api.updateMessageTemplate).toHaveBeenCalledWith('m2', { project_id: 'p1' }))
    expect(api.updateMessageTemplate).toHaveBeenCalledWith('m1', { project_id: null })
  })

  it('says so when no template is approved, instead of offering an empty choice', async () => {
    api.fetchProviderTemplates.mockResolvedValue({ ok: true, detail: null, templates: [] })
    api.fetchMessageTemplates.mockResolvedValue(local({ approval_status: 'draft' }))
    wrap(<WhatsappTemplatesPanel />)
    expect(await screen.findByTestId('wa-tpl-no-approved')).toBeInTheDocument()
  })

  it('shows an error with retry, and hides itself when the server says 403', async () => {
    api.fetchMessageTemplates.mockResolvedValue({ templates: [] })
    api.fetchProviderTemplates.mockRejectedValueOnce(new ApiError('x', 500, null))
    const first = wrap(<WhatsappTemplatesPanel />)
    expect(await screen.findByText('تعذر جلب القوالب')).toBeInTheDocument()
    first.unmount()

    api.fetchProviderTemplates.mockRejectedValue(new ApiError('x', 403, null))
    const { container } = wrap(<WhatsappTemplatesPanel />)
    await waitFor(() => expect(api.fetchProviderTemplates).toHaveBeenCalledTimes(2))
    await waitFor(() => expect(container.querySelector('[data-testid="wa-templates"]')).toBeNull())
  })
})

describe('WhatsappReviewQueue', () => {
  const row = { uuid: 'r1', reference: 'ref-1', reason: 'unknown_outcome', message_type: 'template', template_name: 'welcome_ar', detail: null, since: new Date().toISOString() }

  it('counts the open reviews and shows an empty state when none', async () => {
    api.fetchWhatsappReviews.mockResolvedValue({ reviews: [] })
    wrap(<WhatsappReviewQueue />)
    expect(await screen.findByTestId('wa-review-empty')).toBeInTheDocument()
    expect(screen.getByTestId('wa-review-count')).toHaveTextContent('0')
  })

  it('needs a choice and a confirmation before it resolves, and sends exactly that choice', async () => {
    api.fetchWhatsappReviews.mockResolvedValue({ reviews: [row] })
    api.resolveWhatsappReview.mockResolvedValue({ resolved: true })
    wrap(<WhatsappReviewQueue />)

    expect(await screen.findByTestId('wa-review-count')).toHaveTextContent('1')
    await userEvent.click(screen.getByTestId('wa-review-resolve'))
    expect(screen.getByTestId('wa-review-confirm')).toBeDisabled()
    expect(api.resolveWhatsappReview).not.toHaveBeenCalled()

    await userEvent.click(screen.getByTestId('wa-review-choice-not'))
    await userEvent.click(screen.getByTestId('wa-review-confirm'))
    await waitFor(() => expect(api.resolveWhatsappReview).toHaveBeenCalledWith('r1', false))
  })

  it('shows an error with retry and hides on 403', async () => {
    api.fetchWhatsappReviews.mockRejectedValue(new ApiError('x', 500, null))
    const a = wrap(<WhatsappReviewQueue />)
    expect(await screen.findByText('تعذر جلب المراجعات')).toBeInTheDocument()
    a.unmount()
    api.fetchWhatsappReviews.mockRejectedValue(new ApiError('x', 403, null))
    const { container } = wrap(<WhatsappReviewQueue />)
    await waitFor(() => expect(container.querySelector('[data-testid="wa-reviews"]')).toBeNull())
  })
})
