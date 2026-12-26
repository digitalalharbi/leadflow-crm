import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { HubChannel } from '@/features/integrationHub'
import { ChannelBoard } from './ChannelBoard'

const channel = (over: Partial<HubChannel>): HubChannel => ({
  key: 'meta', kind: 'lead_source', tone: 'ok', state: null, last_sync_at: null, last_event_at: null, next_run_at: null, rows_in: null, rows_out: null, failed: 0, error: null,
  action: 'none', can_pause: false, paused: false, integration_id: null, status: 'connected', expires_at: null, backing_off_until: null, oauth_available: null, test_via: null, ...over,
})

function board(channels: HubChannel[], over: { manage?: boolean; onConnect?: () => void } = {}) {
  return renderWithProviders(
    <ChannelBoard channels={channels} failures={[]} manage={over.manage ?? true} busy={false} state="" onState={vi.fn()}
      onAct={vi.fn()} onConnect={over.onConnect ?? vi.fn()} onOpen={vi.fn()} onFailures={vi.fn()} onPause={vi.fn()} />,
  )
}

describe('ChannelBoard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('offers nothing to press where the platform app is not registered yet', () => {
    board([channel({ key: 'tiktok', status: 'awaiting_credentials', tone: 'warn', action: 'connect', oauth_available: false })])

    // One strip for every channel waiting on the owner; the channel itself is no row and has no button.
    expect(screen.getByTestId('waiting-owner').textContent).toContain('1')
    expect(screen.queryByTestId('integration-tile-tiktok')).toBeNull()
    expect(screen.queryByTestId('action-tiktok')).toBeNull()
  })

  it('gives a source we only listen to one action: open what was turned away, with its reason', () => {
    const onFailures = vi.fn()
    renderWithProviders(
      <ChannelBoard channels={[channel({ key: 'landing_form', status: 'failing', tone: 'error', failed: 2, error: 'HTTP 422', action: 'review' })]} failures={[]} manage busy={false} state="" onState={vi.fn()}
        onAct={vi.fn()} onConnect={vi.fn()} onOpen={vi.fn()} onFailures={onFailures} onPause={vi.fn()} />,
    )

    fireEvent.click(screen.getByTestId('action-landing_form'))
    expect(onFailures).toHaveBeenCalledTimes(1)
    // One way in, not a second triangle beside it.
    expect(screen.queryByTestId('failed-landing_form')).toBeNull()
  })

  it('connects through the card’s one action', () => {
    const onConnect = vi.fn()
    board([channel({ key: 'tiktok', status: 'idle', tone: 'idle', action: 'connect', oauth_available: true })], { onConnect })

    fireEvent.click(screen.getByTestId('action-tiktok'))
    expect(onConnect).toHaveBeenCalledTimes(1)
  })

  it('says a connected channel with nothing received has received nothing', () => {
    board([channel({ key: 'meta', rows_in: null })])

    expect(screen.getByTestId('integration-tile-meta').textContent).toContain(i18n.t('icmd.need.firstLead'))
  })

  it('shows no numbers, no action and no details of an owner-only channel to someone who may not manage', () => {
    board([channel({ key: 'whatsapp', status: 'idle', tone: 'idle', action: 'connect', rows_in: 9, last_sync_at: '2026-12-25T10:00:00Z' })], { manage: false })
    const card = screen.getByTestId('integration-tile-whatsapp')

    expect(screen.queryByTestId('action-whatsapp')).toBeNull()
    expect(screen.queryByTestId('open-whatsapp')).toBeNull()
    expect(card.textContent).toContain(i18n.t('icmd.need.ownerOnly'))
    expect(screen.getByTestId('last-whatsapp').textContent).toContain('—')
  })

  it('puts what needs a person first, then what receives, then what is not linked', () => {
    board([channel({ key: 'meta', rows_in: 4 }), channel({ key: 'tiktok', status: 'idle', tone: 'idle' }), channel({ key: 'snapchat', status: 'failing', tone: 'error', failed: 2 })])

    const order = screen.getAllByRole('listitem').map((li) => li.getAttribute('data-testid'))
    expect(order).toEqual(['integration-tile-snapchat', 'integration-tile-meta', 'integration-tile-tiktok'])
  })

  it('filters by connection state from the strip, not a list', () => {
    board([channel({ key: 'meta' }), channel({ key: 'tiktok', status: 'idle', tone: 'idle' })])

    expect(screen.getAllByRole('listitem').length).toBeGreaterThanOrEqual(2)
    expect(document.querySelector('select')).toBeNull()
  })

  it('shows the linked accounts of an ad connection and the capability marks, and none of it to someone who may not manage an owner channel', () => {
    board([channel({ key: 'tiktok', linked_accounts: 3 }), channel({ key: 'x' }), channel({ key: 'whatsapp', status: 'idle', tone: 'idle' })])

    expect(screen.getByTestId('accounts-tiktok').textContent).toContain('3')
    expect(screen.queryByTestId('accounts-x')).toBeNull()
    expect(screen.getByTestId('caps-tiktok').querySelector('[data-cap="forms"]')).toBeTruthy()
    expect(screen.getByTestId('caps-x').querySelector('[data-cap="forms"]')).toBeNull()
  })

  it('hides the capability marks of an owner-only channel from a person who may not manage', () => {
    board([channel({ key: 'whatsapp', status: 'idle', tone: 'idle' })], { manage: false })

    expect(screen.queryByTestId('caps-whatsapp')).toBeNull()
  })

  it('renders an older connection (no category, no linked accounts, nothing ever counted) and a very large count without breaking', () => {
    board([
      channel({ key: 'google_ads', status: 'connected', tone: 'ok', rows_in: null, last_sync_at: null, last_event_at: null, next_run_at: null, linked_accounts: null }),
      channel({ key: 'snapchat', status: 'connected', tone: 'ok', rows_in: 12_345_678, last_sync_at: '2020-01-01T00:00:00Z', failed: 0 }),
    ])

    expect(screen.queryByTestId('accounts-google_ads')).toBeNull()
    expect(screen.getByTestId('last-google_ads').textContent).toContain('—')
    expect(screen.getByTestId('integration-tile-snapchat').textContent).toMatch(/12|١٢/)
    expect(screen.getByTestId('integration-tile-google_ads').textContent).not.toMatch(/(^|\s)0(\s|$)/)
  })

  it('names the permissions the person did not grant, and says nothing when the grant is unknown', () => {
    board([
      channel({ key: 'linkedin', status: 'connected', rows_in: 3, missing_scopes: ['r_ads_reporting'] }),
      channel({ key: 'snapchat', status: 'connected', rows_in: 3, missing_scopes: null }),
    ])

    expect(screen.getByTestId('integration-tile-linkedin').textContent).toContain('r_ads_reporting')
    expect(screen.getByTestId('integration-tile-snapchat').textContent ?? '').not.toContain(i18n.t('icmd.why.scopes', { scopes: '' }).slice(0, 6))
  })
})
