import { beforeAll, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { ApiError } from '@/lib/apiError'
import { WhatsappTemplatesPanel } from './WhatsappTemplatesPanel'
import { WhatsappReviewQueue } from './WhatsappReviewQueue'

const api = vi.hoisted(() => ({ apiGet: vi.fn() }))
vi.mock('@/lib/api', async (original) => ({ ...(await original<typeof import('@/lib/api')>()), apiGet: api.apiGet }))

beforeAll(async () => { await i18n.changeLanguage('ar') })

function mount(ui: React.ReactElement) {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{ui}</QueryClientProvider>)
}

describe('a refused WhatsApp provider read', () => {
  it('says so in the templates panel instead of leaving a gap', async () => {
    api.apiGet.mockRejectedValue(new ApiError('forbidden', 403))
    mount(<WhatsappTemplatesPanel />)

    expect(await screen.findByTestId('wa-templates-no-access')).toHaveTextContent('ما عندك صلاحية')
  })

  it('says so in the review queue too', async () => {
    api.apiGet.mockRejectedValue(new ApiError('forbidden', 403))
    mount(<WhatsappReviewQueue />)

    expect(await screen.findByTestId('wa-review-no-access')).toHaveTextContent('ما عندك صلاحية')
  })
})
