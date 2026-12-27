import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { InboundBlock } from '@/components/integrations/command/InboundBlock'
import { INBOUND_KINDS, type InboundTally } from '@/features/syncHealth'

const get = vi.fn()
vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), apiGet: (url: string) => get(url) }))

const none = Object.fromEntries(INBOUND_KINDS.map((k) => [k, { count: null, last_at: null }])) as InboundTally
const tally = (over: Partial<InboundTally>): InboundTally => ({ ...none, ...over })
const at = '2026-12-27T08:00:00Z'

const board = (sources: Array<{ id: string; inbound: InboundTally | null }>) => ({ sources, totals: { sources: sources.length, healthy: 0, attention: 0, awaiting: 0 }, generated_at: at })

describe('InboundBlock', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    get.mockReset()
  })

  it('names each cause that was ever counted, in short Saudi words, and nothing else', async () => {
    get.mockResolvedValue(board([{ id: 'a1', inbound: tally({ refused: { count: 3, last_at: at }, duplicate: { count: 5, last_at: at }, malformed: { count: 1, last_at: at } }) }]))
    renderWithProviders(<InboundBlock integrationId="a1" />)

    await waitFor(() => expect(screen.getByTestId('facts-inbound-refused')).toHaveTextContent('توقيع مرفوض'))
    expect(screen.getByTestId('facts-inbound-refused')).toHaveTextContent('3')
    expect(screen.getByTestId('facts-inbound-malformed')).toHaveTextContent('ما انقرأ')
    expect(screen.getByTestId('facts-inbound-duplicate')).toHaveTextContent('موجود عندنا')
    // Never counted is a missing chip, not a zero.
    expect(screen.queryByTestId('facts-inbound-stale')).toBeNull()
    expect(screen.queryByTestId('facts-inbound-failed')).toBeNull()
    expect(screen.queryByTestId('facts-inbound-replay')).toBeNull()
  })

  it('shows English labels in English', async () => {
    await i18n.changeLanguage('en')
    get.mockResolvedValue(board([{ id: 'a1', inbound: tally({ failed: { count: 2, last_at: at } }) }]))
    renderWithProviders(<InboundBlock integrationId="a1" />)

    await waitFor(() => expect(screen.getByTestId('facts-inbound-failed')).toHaveTextContent('Not processed'))
  })

  it('two workspaces: a channel shows only the row of its own integration, never another workspace tally', async () => {
    get.mockResolvedValue(board([
      { id: 'a1', inbound: tally({ refused: { count: 9, last_at: at } }) },
      { id: 'b1', inbound: tally({ stale: { count: 4, last_at: at } }) },
    ]))
    renderWithProviders(<InboundBlock integrationId="b1" />)

    await waitFor(() => expect(screen.getByTestId('facts-inbound-stale')).toHaveTextContent('4'))
    expect(screen.queryByTestId('facts-inbound-refused')).toBeNull()
  })

  it('draws nothing for a pulled source, an unknown integration or a channel with no connection', async () => {
    get.mockResolvedValue(board([{ id: 'p1', inbound: null }]))
    const { unmount } = renderWithProviders(<InboundBlock integrationId="p1" />)
    await waitFor(() => expect(get).toHaveBeenCalled())
    expect(screen.queryByTestId('facts-inbound')).toBeNull()
    unmount()

    renderWithProviders(<InboundBlock integrationId={null} />)
    expect(screen.queryByTestId('facts-inbound')).toBeNull()
  })
})
