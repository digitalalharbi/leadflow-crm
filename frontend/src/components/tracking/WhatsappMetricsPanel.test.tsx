import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { WhatsappMetricsPanel } from './WhatsappMetricsPanel'
import type { WhatsappMetrics } from '@/features/tracking'

let payload: WhatsappMetrics

vi.mock('@/features/tracking', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/tracking')>()),
  fetchWhatsappMetrics: () => Promise.resolve(payload),
  fetchWhatsappInbound: () => Promise.resolve({ messages: [], availability: payload.availability }),
}))

const nulls = { inbound_messages: null, unique_senders: null, new_conversations: null, accepted_leads: null, human_replies: null, qualified_leads: null, appointments: null, conversations: null }

describe('WhatsApp metrics', () => {
  it('shows a dash and the unavailable chip, never zero, with no connection; taps stay a number', async () => {
    payload = { availability: 'unavailable', link_clicks: 15, estimated_unique_visits: 12, metrics: nulls }
    renderWithProviders(<WhatsappMetricsPanel days={30} canSimulate />)
    expect(await screen.findByTestId('wa-unavailable')).toBeInTheDocument()
    expect(screen.getByTestId('wa-messages')).toHaveTextContent('—')
    expect(screen.getByTestId('wa-senders')).toHaveTextContent('—')
    expect(screen.getByTestId('wa-clicks')).toHaveTextContent('15')
    expect(screen.getByTestId('wa-simulate')).toBeInTheDocument()
  })

  it('marks simulated numbers as test data and keeps taps apart from messages', async () => {
    payload = { availability: 'test', link_clicks: 15, estimated_unique_visits: 12, metrics: { inbound_messages: 4, unique_senders: 4, new_conversations: 4, accepted_leads: 0, human_replies: null, qualified_leads: null, appointments: null, conversations: { verified: 3, inferred: 0, unattributed: 1 } } }
    renderWithProviders(<WhatsappMetricsPanel days={30} canSimulate={false} />)
    expect(await screen.findByTestId('wa-test')).toBeInTheDocument()
    expect(screen.getByTestId('wa-messages')).toHaveTextContent('4')
    expect(screen.getByTestId('wa-clicks')).toHaveTextContent('15')
    expect(screen.queryByTestId('wa-simulate')).toBeNull()
  })
})
