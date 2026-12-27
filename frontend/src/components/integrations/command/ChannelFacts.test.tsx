import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ChannelFacts, lagLabel } from '@/components/integrations/command/ChannelFacts'
import type { HubChannel } from '@/features/integrationHub'

const get = vi.fn()
vi.mock('@/lib/api', async (orig) => ({ ...(await orig<typeof import('@/lib/api')>()), apiGet: (url: string) => get(url) }))

const channel = { key: 'meta', integration_id: 'i1', error: 'Token refused', sync: { last_success_at: null }, backing_off_until: null } as unknown as HubChannel

const t = (k: string, o?: Record<string, unknown>) => `${k}:${o?.n}`

describe('ChannelFacts', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    get.mockReset()
    get.mockImplementation(async (url: string) => {
      if (url.includes('coverage')) return { coverage: [{ channel: 'meta', period_days: 30, received: 12, duplicates: 3, rejected: 2, failed: 1, dead: 1, last_event_at: null, quiet_minutes: 90, platform_count: null }] }
      if (url.includes('questions')) return { questions: [{ form: 'A', field: 'budget', answered: 4, distinct: 2, values: [] }] }
      if (url.includes('lifecycle')) return { sources: { meta: null, calls: { status: 'AWAITING_CREDENTIALS', stages: { connect: { status: 'AWAITING_CREDENTIALS' }, probe: { status: null, reason: 'not_built' }, sync: { status: 'AWAITING_CREDENTIALS' }, errors: { status: 'AWAITING_CREDENTIALS' }, retry: { status: null, reason: 'not_built' } } } } }
      return { platforms: { meta: { oauth: { status: 'AWAITING_CREDENTIALS' } } }, summary: { meta: { status: 'AWAITING_CREDENTIALS', awaiting: ['oauth'], owner_needs: ['meta.app_id'] } } }
    })
  })

  it('counts what arrived, refused and stopped, and keeps the platform count a dash', async () => {
    renderWithProviders(<ChannelFacts channel={channel} />)

    await waitFor(() => expect(screen.getByTestId('facts-received')).toHaveTextContent('12'))
    expect(screen.getByTestId('facts-duplicates')).toHaveTextContent('3')
    expect(screen.getByTestId('facts-rejected')).toHaveTextContent('2')
    expect(screen.getByTestId('facts-dead')).toHaveTextContent('1')
    expect(screen.getByTestId('facts-lag')).toHaveTextContent('1')
    expect(screen.getByTestId('facts-platform-count')).toHaveTextContent('—')
    expect(screen.getByTestId('facts-last-ok')).toHaveTextContent('ما صار')
    await waitFor(() => expect(screen.getByTestId('facts-status')).toHaveTextContent('ينتظر مفاتيح'))
    expect(screen.getByTestId('facts-error')).toHaveTextContent('Token refused')
    expect(screen.getByTestId('facts-need-meta.app_id')).toHaveTextContent('meta.app_id')
    await waitFor(() => expect(screen.getByTestId('facts-fields')).toHaveTextContent('budget'))
  })

  it('shows a dash, never zero, for a channel with no connection', () => {
    renderWithProviders(<ChannelFacts channel={{ ...channel, integration_id: null }} />)

    expect(screen.getByTestId('facts-received')).toHaveTextContent('—')
    expect(screen.getByTestId('facts-lag')).toHaveTextContent('—')
  })

  it('writes a lag in its smallest plain unit', () => {
    expect(lagLabel(null, t)).toBe('—')
    expect(lagLabel(5, t)).toBe('ifacts.minutes:5')
    expect(lagLabel(180, t)).toBe('ifacts.hours:3')
    expect(lagLabel(3000, t)).toBe('ifacts.days:2')
  })

  it('shows the lifecycle of a source that is not an ad platform, with a reason for what it cannot do', async () => {
    get.mockImplementation(async (url: string) => {
      if (url.includes('lifecycle')) return { sources: { calls: { status: 'AWAITING_CREDENTIALS', stages: { connect: { status: 'AWAITING_CREDENTIALS' }, probe: { status: null, reason: 'not_built' }, sync: { status: 'AWAITING_CREDENTIALS' }, errors: { status: 'AWAITING_CREDENTIALS' }, retry: { status: null, reason: 'not_built' } } } } }
      if (url.includes('coverage')) return { coverage: [] }
      if (url.includes('questions')) return { questions: [] }
      return { platforms: {}, summary: {} }
    })
    renderWithProviders(<ChannelFacts channel={{ ...channel, key: 'calls' }} />)

    await waitFor(() => expect(screen.getByTestId('lifecycle-chips')).toBeInTheDocument())
    expect(screen.getByTestId('facts-status')).toHaveTextContent('ينتظر مفاتيح')
    expect(document.querySelector('[data-stage="probe"]')).toHaveAttribute('data-status', 'none')
    expect(document.querySelector('[data-stage="connect"]')).toHaveAttribute('data-status', 'AWAITING_CREDENTIALS')
  })
  
  it('opens the list behind a number by the same channel, kind and period the server counted', async () => {
    renderWithProviders(<ChannelFacts channel={channel} />)

    await waitFor(() => expect(screen.getByTestId('facts-received')).toHaveTextContent('12'))
    expect(screen.getByTestId('facts-received')).toHaveAttribute('href', '/leads?source_channel=meta&source_kind=received&source_days=30')
    expect(screen.getByTestId('facts-duplicates')).toHaveAttribute('href', '/leads?source_channel=meta&source_kind=duplicates&source_days=30')
    // A number with no list behind it is not a link.
    expect(screen.getByTestId('facts-failed')).not.toHaveAttribute('href')
  })
})
