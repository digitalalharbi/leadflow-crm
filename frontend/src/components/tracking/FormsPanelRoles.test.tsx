import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'
import { FormsPanel } from './FormsPanel'

describe('forms by role', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('a person who cannot edit sees no create and no duplicate control', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ forms: [] } as never)
    renderWithProviders(<FormsPanel canEdit={false} />)
    await screen.findByTestId('forms-panel').catch(() => null)
    expect(screen.queryByTestId('new-form')).toBeNull()
    expect(screen.queryByTestId('new-form-empty')).toBeNull()
  })

  it('a person who can edit gets the create control', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ forms: [] } as never)
    renderWithProviders(<FormsPanel canEdit />)
    expect(await screen.findByTestId('new-form')).toBeInTheDocument()
  })
})
