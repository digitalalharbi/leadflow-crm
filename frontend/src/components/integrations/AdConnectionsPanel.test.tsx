import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { AdConnectionsPanel } from './AdConnectionsPanel'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import i18n from '@/i18n'

describe('AdConnectionsPanel', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    vi.restoreAllMocks()
  })

  it('ends a failed read in a retry, never in a placeholder that waits forever', async () => {
    vi.spyOn(api, 'apiGet').mockRejectedValue(new Error('boom'))
    renderWithProviders(<AdConnectionsPanel />)

    expect((await screen.findAllByRole('button', { name: /إعادة|حاول|retry/i })).length).toBeGreaterThan(0)
    await vi.waitFor(() => expect(document.querySelectorAll('.skeleton')).toHaveLength(0))
  })
})
