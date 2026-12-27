import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { renderWithProviders } from '@/test/utils'
import { LinkWizard } from './LinkWizard'

const createLink = vi.fn()
const approveHost = vi.fn()
const previewTestLink = vi.fn()

vi.mock('@/features/leads', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/leads')>()),
  fetchProjects: () => Promise.resolve([{ id: 'p1', name: 'الياسمين' }]),
  projectListQuery: { queryKey: ['projects', 'list'], queryFn: () => Promise.resolve([{ id: 'p1', name: 'الياسمين' }]), staleTime: 60_000 },
}))
vi.mock('@/features/properties', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/properties')>()),
  fetchProjectProperties: () => Promise.resolve({ properties: [], summary: {} }),
}))
vi.mock('@/features/tracking', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/tracking')>()),
  fetchAttributionOptions: () => Promise.resolve({ campaigns: [{ id: 'c1', name: 'Summer Launch' }], ads: [], creatives: [], partners: [], reps: [], platforms: [] }),
  createLink: (...a: unknown[]) => createLink(...a),
  approveHost: (...a: unknown[]) => approveHost(...a),
  previewTestLink: (...a: unknown[]) => previewTestLink(...a),
  testLink: () => Promise.resolve({ test: { live: true, allowed: true, type: 'landing_page', host: 'mohtam.test', resolved_url: null, open_url: null } }),
}))
vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchForms: () => Promise.resolve([{ id: 'f1', name: 'نموذج الاهتمام', status: 'published', fields: [], steps: 1 }]),
  fetchDestinations: () => Promise.resolve([{ id: 'd1', name: 'GA4 الرئيسي', is_enabled: true, readiness: 'ready', project: null }]),
}))

const made = { id: 'l1', token: 'tok123', url: 'https://mohtam.test/t/tok123', landing_url: 'https://mohtam.test/l/tok123', name: 'x' }

const setup = () => renderWithProviders(<LinkWizard open onClose={vi.fn()} onAnalytics={vi.fn()} onQr={vi.fn()} />)

beforeEach(() => {
  createLink.mockReset().mockResolvedValue({ link: made })
  approveHost.mockReset().mockResolvedValue({ host: { id: 1, host: 'example.sa', created_at: '' } })
})

async function toDestination(user: ReturnType<typeof userEvent.setup>) {
  await screen.findByTestId('wizard-step-project')
  await waitFor(() => expect(screen.getByRole('radio', { name: 'الياسمين' })).toBeInTheDocument())
  await user.click(screen.getByTestId('wizard-project-p1'))
  await user.click(screen.getByTestId('wizard-next'))
  await user.click(screen.getByTestId('wizard-channel-meta'))
  await waitFor(() => expect(screen.getByRole('radio', { name: 'Summer Launch' })).toBeInTheDocument())
  await user.click(screen.getByTestId('wizard-campaign-c1'))
  await user.click(screen.getByTestId('wizard-next'))
}

describe('the link builder', () => {
  it('opens on the project and will not go on without one', async () => {
    setup()
    await screen.findByTestId('wizard-step-project')

    expect(screen.getByTestId('wizard-next')).toBeDisabled()
    expect(screen.getByTestId('wizard-steps').querySelectorAll('li')).toHaveLength(5)
  })

  it('suggests a name from the project, the channel and the campaign', async () => {
    const user = userEvent.setup()
    setup()
    await toDestination(user)
    await user.click(screen.getByTestId('wizard-back'))

    expect(screen.getByTestId('wizard-name')).toHaveAttribute('placeholder', expect.stringContaining('الياسمين'))
    expect(screen.getByTestId('wizard-name')).toHaveAttribute('placeholder', expect.stringContaining('Summer Launch'))
  })

  it('a landing page needs a form; a redirect needs an address', async () => {
    const user = userEvent.setup()
    setup()
    await toDestination(user)

    expect(screen.getByTestId('wizard-next')).toBeDisabled()
    await user.click(screen.getByTestId('dest-form-pick-f1'))
    expect(screen.getByTestId('wizard-next')).toBeEnabled()

    await user.click(screen.getByTestId('dest-type-web'))
    expect(screen.getByTestId('wizard-next')).toBeDisabled()
    await user.type(screen.getByTestId('dest-url'), 'https://example.sa/p')
    expect(screen.getByTestId('wizard-next')).toBeEnabled()
  })

  it('a WhatsApp link is made from a number, and says a short reference is added', async () => {
    const user = userEvent.setup()
    setup()
    await toDestination(user)
    await user.click(screen.getByTestId('dest-type-whatsapp'))

    expect(screen.getByTestId('wizard-next')).toBeDisabled()
    await user.type(screen.getByTestId('dest-wa-number'), '0512345678')
    await user.type(screen.getByTestId('dest-wa-text'), 'السلام عليكم')
    expect(screen.getByTestId('wizard-next')).toBeEnabled()
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-create'))

    await screen.findByTestId('wizard-made')
    expect(createLink).toHaveBeenCalledWith(expect.objectContaining({ destination_type: 'whatsapp', whatsapp_number: '0512345678', whatsapp_text: 'السلام عليكم', landing_form_id: null, destination_url: null }))
  })

  it('an address on a host nobody approved goes back to the destination, where one press approves it', async () => {
    const { ApiError } = await import('@/lib/apiError')
    createLink.mockRejectedValueOnce(new ApiError('validation', 422, { destination_url: ['approve_host:example.sa'] }))
    const user = userEvent.setup()
    setup()
    await toDestination(user)
    await user.click(screen.getByTestId('dest-type-web'))
    await user.type(screen.getByTestId('dest-url'), 'https://example.sa/p')
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-create'))

    const approve = await screen.findByTestId('dest-approve')
    expect(approve).toHaveTextContent('example.sa')
    await user.click(approve)
    expect(approveHost).toHaveBeenCalledWith('example.sa')
    expect(await screen.findByTestId('dest-approved')).toBeInTheDocument()
  })

  it('opens the final address once before saving, shows each check, and saves nothing', async () => {
    previewTestLink.mockResolvedValue({ check: { ok: false, status: 302, final_url: 'https://example.sa/p?utm_source=facebook', host: 'example.sa', redirect_to: 'other.sa', reason: 'redirects', checks: { https: true, public_host: true, resolved: true, reachable: true, utm: true } } })
    const user = userEvent.setup()
    setup()
    await toDestination(user)
    await user.click(screen.getByTestId('dest-type-web'))
    await user.type(screen.getByTestId('dest-url'), 'https://example.sa/p')
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(await screen.findByTestId('wizard-preview-test'))

    expect(await screen.findByTestId('wizard-preview-result')).toHaveAttribute('data-ok', 'false')
    expect(screen.getByTestId('preview-check-utm')).toHaveAttribute('data-pass', 'true')
    expect(screen.getByTestId('preview-verdict')).toHaveTextContent('other.sa')
    expect(previewTestLink).toHaveBeenCalledWith('https://example.sa/p', expect.objectContaining({ utm_source: 'facebook' }))
    expect(createLink).not.toHaveBeenCalled()
  })

  it('fills the UTMs a platform expects, and the campaign from its name', async () => {
    const user = userEvent.setup()
    setup()
    await toDestination(user)
    await user.click(screen.getByTestId('dest-form-pick-f1'))
    await user.click(screen.getByTestId('wizard-next'))

    expect(screen.getByTestId('wizard-utm-source')).toHaveValue('facebook')
    expect(screen.getByTestId('wizard-utm-medium')).toHaveValue('paid_social')
    expect(screen.getByTestId('wizard-utm-campaign')).toHaveValue('summer_launch')
    expect(await screen.findByTestId('wizard-destinations')).toHaveTextContent('GA4 الرئيسي')
  })

  it('holds a bad custom parameter name back with a reason', async () => {
    const user = userEvent.setup()
    setup()
    await toDestination(user)
    await user.click(screen.getByTestId('dest-form-pick-f1'))
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-add-param'))
    await user.type(within0('wizard-param-0')[0], 'bad name')

    expect(screen.getByTestId('wizard-next')).toBeDisabled()
    expect(screen.getByRole('alert')).toBeInTheDocument()
  })

  it('creates exactly what was reviewed, then hands over the link with what to do next', async () => {
    const user = userEvent.setup()
    setup()
    await toDestination(user)
    await user.click(screen.getByTestId('dest-form-pick-f1'))
    await user.click(screen.getByTestId('wizard-next'))
    await user.click(screen.getByTestId('wizard-add-param'))
    await user.type(within0('wizard-param-0')[0], 'agent_code')
    await user.type(within0('wizard-param-0')[1], 'A7')
    await user.click(screen.getByTestId('wizard-next'))

    expect(screen.getByTestId('review-url')).toHaveTextContent('utm_source=facebook')
    expect(screen.getByTestId('review-url')).toHaveTextContent('agent_code=A7')
    await user.click(screen.getByTestId('wizard-create'))

    await screen.findByTestId('wizard-made')
    expect(createLink).toHaveBeenCalledWith(expect.objectContaining({
      project_id: 'p1', campaign_id: 'c1', channel: 'meta', destination_type: 'landing_page', landing_form_id: 'f1', destination_url: null,
      link_source: { platform: 'meta' },
      utm_source: 'facebook', utm_medium: 'paid_social', utm_campaign: 'summer_launch', custom_params: { agent_code: 'A7' },
    }))
    expect(screen.getByTestId('wizard-url')).toHaveTextContent('https://mohtam.test/t/tok123')
    for (const id of ['wizard-copy', 'wizard-qr', 'wizard-preview', 'wizard-test', 'wizard-analytics']) expect(screen.getByTestId(id)).toBeInTheDocument()
  })
})

/** The two inputs of a custom-parameter row. */
function within0(testId: string): HTMLElement[] {
  return Array.from(screen.getByTestId(testId).querySelectorAll('input'))
}
