import { describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { ConnectAssistantPage } from './ConnectAssistant'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'

describe('ConnectAssistantPage', () => {
  it('asks read only by default, switches to read and edit by a chip, and sends that choice', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ name: 'مساعد', host: 'assistant.example.test' } as never)
    const post = vi.spyOn(api, 'apiPost').mockResolvedValue({ redirect: 'about:blank' } as never)
    renderWithProviders(<ConnectAssistantPage />, { route: '/connect?client_id=c&redirect_uri=https://assistant.example.test/cb&code_challenge=x' })

    expect(await screen.findByTestId('assistant-card')).toHaveAttribute('data-tone', 'good')
    expect(screen.getByTestId('assistant-access-read')).toHaveAttribute('aria-checked', 'true')
    // What it never does by itself is listed as four marks, not a sentence.
    for (const key of ['send', 'spend', 'access', 'delete']) expect(screen.getByTestId(`assistant-waits-${key}`)).toBeInTheDocument()

    await userEvent.click(screen.getByTestId('assistant-access-write'))
    expect(screen.getByTestId('assistant-card')).toHaveAttribute('data-tone', 'warn')

    await userEvent.click(screen.getByTestId('assistant-approve'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/assistant-approval', expect.objectContaining({ write: true, client_id: 'c' })))
  })
})
