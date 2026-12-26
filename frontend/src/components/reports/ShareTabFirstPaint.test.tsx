import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

let release: () => void = () => {}
const gate = new Promise<void>((r) => { release = r })

vi.mock('@/features/reportShares', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/reportShares')>()),
  fetchShares: () => gate.then(() => ({ shares: [], templates: [{ key: 'executive', sections: {}, layout: [] }], sections: [], money: [], presets: [], unavailable: [] })),
}))

import { ShareTab } from './ShareTab'

describe('ShareTab first paint', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('shows the new-share button at once, waiting, and enables it when the templates arrive', async () => {
    renderWithProviders(<ShareTab />)
    const button = screen.getByTestId('new-share')
    expect(button).toBeDisabled()
    release()
    await waitFor(() => expect(screen.getByTestId('new-share')).toBeEnabled())
  })
})
