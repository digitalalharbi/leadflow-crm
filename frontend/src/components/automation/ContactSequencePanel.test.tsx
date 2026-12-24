import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ContactSequencePanel } from './ContactSequencePanel'

const get = vi.fn()
const put = vi.fn()
const post = vi.fn()
vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: (...args: unknown[]) => get(...args),
  apiPut: (...args: unknown[]) => put(...args),
  apiPost: (...args: unknown[]) => post(...args),
}))

const base = { id: 'x', is_enabled: false, first_due_minutes: 15, gaps: [180, 1440, 2880, 4320], max_attempts: 5, working_hours_only: true, missed_grace_minutes: 60, max_missed: 2, version: 1, message_template: null, opt_out_footer: null, step_messages: [null, null, null, null, null], placeholders: ['name', 'agent', 'company', 'project', 'city'], preview: { text: 'x', footer: 'f', sample: true }, defaults: { message_template: 'هلا {{name}}', opt_out_footer: 'للإيقاف أرسل: إيقاف' }, limits: { first_due: [1, 10080], gap: [5, 43200], gaps: [1, 8], attempts: [1, 15], template: 600, footer: 160 } }

describe('ContactSequencePanel', () => {
  beforeEach(async () => {
    get.mockReset(); put.mockReset(); post.mockReset()
    await i18n.changeLanguage('en')
    get.mockImplementation((url: string) => Promise.resolve(url.endsWith('/runs')
      ? { runs: [{ id: 'r1', status: 'failed', stop_reason: null, attempts: 2, missed: 0, next_due_at: null, last_error: 'boom', lead: { id: 'l1', name: 'Saad' } }] }
      : { sequence: base, stats: { active: 2, completed: 0, stopped: 1, exhausted: 0, failed: 1 } }))
    put.mockResolvedValue({ sequence: base })
    post.mockResolvedValue({ run: { id: 'r1', status: 'active' } })
  })

  it('saves a choice made on a chip and offers a retry only on a stuck run', async () => {
    renderWithProviders(<ContactSequencePanel />)

    fireEvent.click(await screen.findByTestId('sequence-enabled-on'))
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { is_enabled: true }))

    fireEvent.click(screen.getByTestId('sequence-pace-intensive'))
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { gaps: [60, 180, 720, 1440] }))

    fireEvent.click(await screen.findByTestId('sequence-retry'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/automation/sequence/runs/r1/retry', {}))
  })

  it('takes a custom first-try interval, refusing what the server would refuse', async () => {
    renderWithProviders(<ContactSequencePanel />)

    fireEvent.click(await screen.findByTestId('sequence-first-chips-custom'))
    const number = await screen.findByTestId('sequence-first-number')

    fireEvent.change(number, { target: { value: '0' } })
    expect(screen.getByTestId('sequence-first-problem')).toBeInTheDocument()
    expect(screen.getByTestId('sequence-first-apply')).toBeDisabled()

    fireEvent.change(number, { target: { value: '2.5' } })
    expect(screen.getByTestId('sequence-first-problem')).toBeInTheDocument()

    fireEvent.change(number, { target: { value: '99999' } })
    expect(screen.getByTestId('sequence-first-problem')).toBeInTheDocument()

    fireEvent.change(number, { target: { value: '45' } })
    expect(screen.queryByTestId('sequence-first-problem')).toBeNull()
    fireEvent.click(screen.getByTestId('sequence-first-apply'))
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { first_due_minutes: 45 }))

    // A unit is a chip: 2 hours is 120 minutes.
    fireEvent.change(number, { target: { value: '2' } })
    fireEvent.click(screen.getByTestId('sequence-first-unit-hour'))
    fireEvent.click(screen.getByTestId('sequence-first-apply'))
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { first_due_minutes: 120 }))
  })

  it('edits the gaps one by one and saves the whole list once', async () => {
    renderWithProviders(<ContactSequencePanel />)

    fireEvent.click(await screen.findByTestId('sequence-pace-custom'))
    expect(screen.getByTestId('sequence-gaps-save')).toBeDisabled()

    fireEvent.click(screen.getByTestId('sequence-gap-field-0-chips-custom'))
    fireEvent.click(screen.getByTestId('sequence-gap-field-0-unit-min'))
    fireEvent.change(screen.getByTestId('sequence-gap-field-0-number'), { target: { value: '90' } })
    fireEvent.click(screen.getByTestId('sequence-gap-field-0-apply'))
    fireEvent.click(screen.getByTestId('sequence-gap-remove-3'))
    fireEvent.click(screen.getByTestId('sequence-gaps-save'))

    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { gaps: [90, 1440, 2880] }))
  })

  it('always shows the opt-out line under the message and refuses one that names no stop word', async () => {
    renderWithProviders(<ContactSequencePanel />)

    expect(await screen.findByTestId('sequence-bubble-footer')).toHaveTextContent('للإيقاف أرسل: إيقاف')

    fireEvent.change(screen.getByTestId('sequence-footer'), { target: { value: 'شكرًا لوقتك' } })
    expect(screen.getByTestId('sequence-footer-problem')).toBeInTheDocument()
    expect(screen.getByTestId('sequence-message-save')).toBeDisabled()
    // The bubble keeps the product's own line until the wording is one that works.
    expect(screen.getByTestId('sequence-bubble-footer')).toHaveTextContent('للإيقاف أرسل: إيقاف')

    fireEvent.change(screen.getByTestId('sequence-footer'), { target: { value: 'رد بكلمة إيقاف لو ما تبي رسائل' } })
    fireEvent.click(screen.getByTestId('sequence-ph-name'))
    fireEvent.click(screen.getByTestId('sequence-message-save'))
    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { message_template: '{{name}}', opt_out_footer: 'رد بكلمة إيقاف لو ما تبي رسائل' }))
  })

  it('writes a different message per attempt, previews it, and falls back to the general one when blank', async () => {
    renderWithProviders(<ContactSequencePanel />)

    // No wording of its own: the bubble shows the general (default) one.
    expect(await screen.findByTestId('sequence-step-bubble')).toHaveTextContent('هلا')
    expect(screen.getByTestId('sequence-steps-save')).toBeDisabled()

    fireEvent.change(screen.getByTestId('sequence-step-text'), { target: { value: 'أول مرة' } })
    expect(screen.getByTestId('sequence-step-bubble')).toHaveTextContent('أول مرة')

    fireEvent.click(screen.getByTestId('sequence-step-pick-2'))
    fireEvent.change(screen.getByTestId('sequence-step-text'), { target: { value: 'آخر محاولة' } })
    // A field nothing can fill is refused before it is sent, like the server does.
    fireEvent.click(screen.getByTestId('sequence-step-ph-name'))
    fireEvent.change(screen.getByTestId('sequence-step-text'), { target: { value: 'هلا {{nmae}}' } })
    expect(screen.getByTestId('sequence-step-problem')).toBeInTheDocument()
    expect(screen.getByTestId('sequence-steps-save')).toBeDisabled()
    fireEvent.change(screen.getByTestId('sequence-step-text'), { target: { value: 'آخر محاولة' } })
    fireEvent.click(screen.getByTestId('sequence-steps-save'))

    await waitFor(() => expect(put).toHaveBeenCalledWith('/automation/sequence', { step_messages: ['أول مرة', null, 'آخر محاولة', null, null] }))
  })
})
