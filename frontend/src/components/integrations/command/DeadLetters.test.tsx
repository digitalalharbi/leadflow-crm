import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { DeadLetters } from '@/components/integrations/command/DeadLetters'

const get = vi.fn()
const post = vi.fn()
vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), apiGet: (u: string) => get(u), apiPost: (u: string, b: unknown) => post(u, b) }))

describe('DeadLetters', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    get.mockReset(); post.mockReset()
    get.mockResolvedValue({ dead_letters: [{ id: 'i1:r1', channel: 'meta', row_key: 'r1', reason: 'Bad row', attempts: 5, last_failed_at: null }] })
    post.mockResolvedValue({ results: [{ id: 'i1:r1', ok: true, result: 'done' }] })
  })

  it('renders nothing while no row is stopped', async () => {
    get.mockResolvedValue({ dead_letters: [] })
    renderWithProviders(<DeadLetters channel="meta" />)

    await waitFor(() => expect(get).toHaveBeenCalled())
    expect(screen.queryByTestId('dead-letters')).toBeNull()
  })

  it('tries a row again only after a second named step', async () => {
    renderWithProviders(<DeadLetters channel="meta" />)

    await waitFor(() => expect(screen.getByTestId('dead-retry-r1')).toBeInTheDocument())
    fireEvent.click(screen.getByTestId('dead-retry-r1'))
    expect(post).not.toHaveBeenCalled()

    fireEvent.click(await screen.findByTestId('dead-retry-r1-confirm'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/integrations/hub/dead-letters/retry', { ids: ['i1:r1'] }))
  })
})
