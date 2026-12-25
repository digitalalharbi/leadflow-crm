import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { ConnectWizard } from './ConnectWizard'

const connection = (over: Record<string, unknown>) => ({ connection: { platform: 'tiktok', filled: [], oauth: { supported: true }, app_state: 'ready', ...over } })

function mock(conn: Record<string, unknown>) {
  vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url.startsWith('/ad-connections/') ? conn : url === '/projects' ? [] : {}) as never)
}

describe('ConnectWizard', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('offers no button and no key field while the platform app is not registered', async () => {
    mock(connection({ app_state: 'missing' }))
    renderWithProviders(<ConnectWizard platform="tiktok" onClose={vi.fn()} />)

    expect(await screen.findByTestId('wizard-awaiting')).toBeTruthy()
    expect(screen.queryByTestId('wizard-approve-button')).toBeNull()
    expect(document.querySelector('input')).toBeNull()
    expect((screen.getByTestId('wizard-next') as HTMLButtonElement).disabled).toBe(true)
  })

  it('offers the approval button when the app is ready, and moves on once approved', async () => {
    mock(connection({}))
    const { unmount } = renderWithProviders(<ConnectWizard platform="tiktok" onClose={vi.fn()} />)
    expect(await screen.findByTestId('wizard-approve-button')).toBeTruthy()
    unmount()

    mock(connection({ filled: ['access_token'] }))
    renderWithProviders(<ConnectWizard platform="tiktok" onClose={vi.fn()} />)
    await waitFor(() => expect(screen.getByTestId('wizard-approved')).toBeTruthy())
    expect((screen.getByTestId('wizard-next') as HTMLButtonElement).disabled).toBe(false)
    fireEvent.click(screen.getByTestId('wizard-next'))
  })

  it('skips the project and form steps for a platform with no lead forms', async () => {
    mock(connection({ platform: 'x' }))
    renderWithProviders(<ConnectWizard platform="x" onClose={vi.fn()} />)

    const steps = await screen.findByTestId('wizard-steps')
    expect(steps.querySelectorAll('li').length).toBe(3)
  })
})
