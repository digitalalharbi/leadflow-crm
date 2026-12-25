import { fireEvent, screen, waitFor } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { renderWithProviders } from '@/test/utils'
import { apiPatch } from '@/lib/api'
import { AnomalySettingsPanel } from './AnomalySettingsPanel'

vi.mock('@/lib/api', () => ({
  apiGet: vi.fn().mockImplementation((path: string) => Promise.resolve(path === '/anomaly-settings'
    ? {
        project: null,
        alerts: [
          { kind: 'lead_spike', enabled: true, enabled_source: 'default', threshold: { value: 50, source: 'default', workspace: 50, default: 50, min: 10, max: 500, unit: 'percent' } },
          { kind: 'tracking_drop', enabled: false, enabled_source: 'workspace', threshold: null },
        ],
      }
    : [])),
  apiPatch: vi.fn().mockResolvedValue({ project: null, alerts: [] }),
}))

describe('alert settings as cards', () => {
  it('draws one card per alert, keeps its test ids and flips the switch', async () => {
    renderWithProviders(<AnomalySettingsPanel />)

    const first = await screen.findByTestId('alert-lead_spike')
    expect(first).toHaveAttribute('data-enabled', 'true')
    expect(screen.getByTestId('alert-tracking_drop')).toHaveAttribute('data-enabled', 'false')
    expect(screen.getByTestId('alert-value-lead_spike')).toBeInTheDocument()

    fireEvent.click(screen.getByTestId('alert-enabled-tracking_drop'))
    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/anomaly-settings', { alerts: { tracking_drop: { enabled: true } }, project_id: undefined }))
  })
})
