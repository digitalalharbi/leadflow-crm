import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { SnapchatForms, formTone } from './SnapchatForms'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

const forms = { supported: true, forms: [{ external_id: 'F1', name: 'Ramadan form' }, { external_id: 'F2', name: 'Eid form' }] }
const hook = { webhook_url: 'https://mohtam.test/api/v1/integrations/snapchat/webhook/abc', forms: [] as Array<Record<string, unknown>> }

describe('SnapchatForms', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
    hook.forms = []
  })

  const mockGets = () => vi.spyOn(api, 'apiGet').mockImplementation((url: string) =>
    Promise.resolve(url.endsWith('/lead-forms') ? forms : hook) as never)

  it('picks a form as a chip and shows the secret once, with copy, then never again', async () => {
    mockGets()
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ ok: true, form_id: 'F1', webhook_url: hook.webhook_url, secret: 'S3CR3T-VALUE' } as never)
    renderWithProviders(<SnapchatForms />)

    fireEvent.click(await screen.findByTestId('snap-form-pick-F1'))
    fireEvent.click(screen.getByTestId('snap-form-register'))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/ad-connections/snapchat/lead-webhook', { form_id: 'F1' }))
    expect(await screen.findByText('S3CR3T-VALUE')).toBeInTheDocument()
    expect(screen.getByTestId('snap-form-url')).toHaveTextContent('/webhook/abc')

    fireEvent.click(screen.getByTestId('snap-form-secret-done'))
    expect(screen.queryByText('S3CR3T-VALUE')).not.toBeInTheDocument()
    expect(document.body.textContent).not.toContain('S3CR3T-VALUE')
  })

  it('shows delivery per form: a dash before the first lead, a count after, failing when none was taken', async () => {
    hook.forms = [
      { form_id: 'F1', registered_at: null, last_delivery_at: '2026-12-20T10:00:00Z', received: 4, failed: 0 },
      { form_id: 'F2', registered_at: null, last_delivery_at: null, received: null, failed: 0 },
      { form_id: 'F3', registered_at: null, last_delivery_at: '2026-12-20T10:00:00Z', received: 0, failed: 2 },
    ]
    mockGets()
    renderWithProviders(<SnapchatForms />)

    expect(await screen.findByTestId('snap-form-F1')).toHaveAttribute('data-tone', 'ok')
    expect(screen.getByTestId('snap-form-F2')).toHaveAttribute('data-tone', 'waiting')
    expect(screen.getByTestId('snap-form-F2')).toHaveTextContent('—')
    expect(screen.getByTestId('snap-form-F3')).toHaveAttribute('data-tone', 'error')
  })

  it('classifies a form from its own counts only', () => {
    expect(formTone({ form_id: 'a', registered_at: null, last_delivery_at: null, received: null, failed: 0 })).toBe('waiting')
    expect(formTone({ form_id: 'a', registered_at: null, last_delivery_at: null, received: 1, failed: 3 })).toBe('ok')
  })
})
