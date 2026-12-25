import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { ImportModal } from './ImportModal'

describe('ImportModal', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('maps each column with chips, never a dropdown, and sends the chosen mapping', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({ projects: [] } as never)
    vi.spyOn(api.http, 'post').mockResolvedValue({ data: { data: { import: { id: 'imp1' }, headers: ['Mobile', 'Notes'], suggested_mapping: { Mobile: 'phone' }, target_fields: ['full_name', 'phone', 'city'] } } } as never)
    const process = vi.spyOn(api, 'apiPost').mockResolvedValue({} as never)
    renderWithProviders(<ImportModal open onClose={vi.fn()} projectFromLink={null} />)

    const input = document.querySelector('input[type="file"]') as HTMLInputElement
    fireEvent.change(input, { target: { files: [new File(['Mobile,Notes\n0512345678,x'], 'leads.csv', { type: 'text/csv' })] } })

    await screen.findByTestId('map-Mobile')
    expect(document.querySelectorAll('select').length).toBe(0)
    expect(screen.getByTestId('map-Mobile-target-phone').getAttribute('aria-checked')).toBe('true')
    expect(screen.getByTestId('map-Notes-target-default').getAttribute('aria-checked')).toBe('true')

    fireEvent.click(screen.getByTestId('map-Notes-target-city'))
    expect(screen.getByTestId('map-Notes-target-city').getAttribute('aria-checked')).toBe('true')
    fireEvent.click(screen.getByTestId('map-Mobile-target-default'))
    expect(screen.getByTestId('map-Mobile-target-default').getAttribute('aria-checked')).toBe('true')

    fireEvent.click(screen.getByRole('button', { name: i18n.t('imports.startImport') }))
    await waitFor(() => expect(process).toHaveBeenCalledWith('/imports/imp1/process', { mapping: { Notes: 'city' } }))
  })
})
