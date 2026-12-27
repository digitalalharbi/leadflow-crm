import { describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { SourceCard, type SourceCardActions } from './SourceCard'
import type { IntegrationCard } from '@/types/api'

const no = () => false
const actions = { connect: vi.fn(), connecting: no, authorizeMeta: vi.fn(), authorizing: false, openAccount: vi.fn(), sync: vi.fn(), syncing: no, importHistory: vi.fn(), importingHistory: no, probe: vi.fn(), probing: no } as unknown as SourceCardActions

const card = (over: Partial<IntegrationCard>): IntegrationCard => ({
  provider: 'tiktok', required_credentials: [], approval_only: true, pulls_leads: true, status: 'not_connected', integration: null, ...over,
}) as IntegrationCard

describe('SourceCard missing chips', () => {
  it('shows one small chip per missing name for an admin', () => {
    renderWithProviders(<SourceCard card={card({ missing: ['platform_app', 'workspace_approval'] })} actions={actions} />)
    const list = screen.getByTestId('missing-tiktok')
    expect(list.querySelectorAll('li')).toHaveLength(2)
  })

  it('shows nothing when the list is absent (not an admin) or empty', () => {
    renderWithProviders(<SourceCard card={card({})} actions={actions} />)
    expect(screen.queryByTestId('missing-tiktok')).toBeNull()
    renderWithProviders(<SourceCard card={card({ missing: [] })} actions={actions} />)
    expect(screen.queryByTestId('missing-tiktok')).toBeNull()
  })
})
