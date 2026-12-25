import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { renderWithProviders } from '@/test/utils'
import type { FormField } from '@/features/hub'
import { CompletionTest } from './CompletionTest'

const dry = vi.fn()
vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  dryRunForm: (...a: unknown[]) => dry(...a),
}))

const field = (over: Partial<FormField>): FormField => ({ key: 'k', type: 'text', label: 'x', required: false, hidden: false, mapping: 'none', ...over })
const fields = [field({ key: 'name', label: 'الاسم', mapping: 'lead.full_name' }), field({ key: 'mobile', type: 'phone', label: 'الجوال', required: true, mapping: 'lead.phone' }), field({ key: 'h', type: 'heading', label: 'عنوان' })]

describe('the completion test', () => {
  it('sends what was typed, shows what would happen, and says nothing was written', async () => {
    dry.mockResolvedValue({ ok: true, written: false, lead: { name: 'سعد', phone: '+966512345678', project: 'النرجس' }, would_rejoin: true, reaches: true })
    const user = userEvent.setup()
    renderWithProviders(<CompletionTest formId="f1" fields={fields} consentRequired />)

    await user.click(screen.getByTestId('completion-test-open'))
    expect(screen.queryByTestId('test-h')).toBeNull()
    await user.type(screen.getByTestId('test-name'), 'سعد')
    await user.type(screen.getByTestId('test-mobile'), '0512345678')
    await user.click(screen.getByTestId('test-consent'))
    await user.click(screen.getByTestId('completion-test-run'))

    expect(await screen.findByTestId('completion-result')).toHaveAttribute('data-ok', 'true')
    expect(dry).toHaveBeenCalledWith('f1', { name: 'سعد', mobile: '0512345678' }, true)
    expect(screen.getByTestId('test-phone')).toHaveTextContent('+966512345678')
    expect(screen.getByTestId('test-rejoin')).toHaveAttribute('data-tone', 'warn')
    expect(screen.getByTestId('test-written')).toBeInTheDocument()
  })

  it('is closed to a page with unsaved changes', () => {
    renderWithProviders(<CompletionTest formId="f1" fields={fields} consentRequired disabled />)
    expect(screen.getByTestId('completion-test-open')).toBeDisabled()
  })
})
