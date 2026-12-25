import { beforeAll, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { CampaignSteps } from './CampaignSteps'
import type { MessageCampaign } from '@/features/messageCampaigns'

const api = vi.hoisted(() => ({ apiPut: vi.fn() }))
vi.mock('@/lib/api', async (original) => ({ ...(await original<typeof import('@/lib/api')>()), apiPut: api.apiPut }))

const base = { uuid: 'c1', name: 'حملة', status: 'done', filters: {}, template: { uuid: 't1', name: 'أول' }, audience_count: 3, queued_count: 3, skipped_count: 0, approved_at: null, scheduled_at: null, finished_at: null, created_at: null, delivery: { pending: 0, sent: 3, delivered: 0, read: 0, failed: 0 } } as unknown as MessageCampaign
const templates = [{ uuid: 't1', name: 'أول' }, { uuid: 't2', name: 'متابعة' }]
const mount = (campaign: MessageCampaign) => render(<QueryClientProvider client={new QueryClient()}><CampaignSteps campaign={campaign} templates={templates} /></QueryClientProvider>)

beforeAll(async () => { await i18n.changeLanguage('ar') })

describe('campaign follow-up steps', () => {
  it('saves chosen follow-ups and says they write a draft that waits for approval', async () => {
    api.apiPut.mockResolvedValue({ campaign: base })
    mount(base)
    fireEvent.click(screen.getByTestId('steps-toggle-c1'))
    fireEvent.click(await screen.findByTestId('step-add'))
    fireEvent.click(screen.getByTestId('step-delay-0-24'))
    fireEvent.click(screen.getByTestId('step-template-0-t2'))
    expect(screen.getByTestId('steps-editor-c1')).toHaveTextContent('مسودة')
    fireEvent.click(screen.getByTestId('steps-save'))

    await waitFor(() => expect(api.apiPut).toHaveBeenCalledWith('/message-campaigns/c1/steps', { steps: [{ template_uuid: 't2', delay_hours: 24 }] }))
  })

  it('shows written steps by state and cannot be edited once one was drafted', () => {
    mount({ ...base, steps: [{ uuid: 's1', position: 1, delay_hours: 72, template: { uuid: 't2', name: 'متابعة' }, state: 'drafted' }] })

    expect(screen.getByTestId('step-s1')).toHaveAttribute('data-state', 'drafted')
    expect(screen.queryByTestId('steps-toggle-c1')).toBeNull()
  })
})
