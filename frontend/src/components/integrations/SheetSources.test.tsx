import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { SheetSources } from './SheetSources'

vi.mock('@/lib/googlePicker', () => ({ pickSpreadsheet: vi.fn().mockResolvedValue({ id: 'sheet-1', name: 'Leads sheet' }) }))

describe('SheetSources, connecting a sheet', () => {
  beforeEach(async () => {
    useAuth.setState({ user: { id: 'u', role: 'admin', permissions: ['projects.view', 'leads.view', 'leads.export', 'dashboard.view', 'analytics.view', 'automation.view'] } as unknown as User });
    await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('picks the tab and the project with chips (no dropdowns) and sends the choice', async () => {
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
      if (url === '/integrations/sheets') return { sources: [], connection: { connected: true, status: 'ok', last_error: null, oauth_configured: true, picker_configured: true }, mappable: ['phone', 'full_name'] } as never
      if (url.startsWith('/integrations/sheets/tabs')) return { tabs: ['Sheet1', 'Archive'], name: 'Leads sheet' } as never
      if (url === '/projects') return { projects: [{ id: 7, uuid: 'p-7', name: 'Project Seven' }] } as never

      return {} as never
    })
    const post = vi.spyOn(api, 'apiPost').mockImplementation(async (url: string) => {
      if (url === '/integrations/google/picker') return { access_token: 't', developer_key: 'k', app_id: 'a' } as never
      if (url === '/integrations/sheets/preview') return { headers: ['Phone'], rows: [['0512345678']], mapped: [], guess: { usable: true, mapping: { phone: 'Phone' }, confidence: { phone: 1 }, ambiguous: [], custom: {} } } as never

      return {} as never
    })

    renderWithProviders(<SheetSources />)
    fireEvent.click(await screen.findByTestId('empty-connect-sheet'))
    fireEvent.click(await screen.findByTestId('choose-spreadsheet'))

    expect(document.querySelectorAll('select').length).toBe(0)
    const archive = await screen.findByTestId('sheet-tab-Archive')
    fireEvent.click(archive)
    expect(archive.getAttribute('aria-checked')).toBe('true')

    const project = await screen.findByTestId('sheet-project-7')
    fireEvent.click(project)
    expect(project.getAttribute('aria-pressed')).toBe('true')

    fireEvent.click(await screen.findByTestId('save-sheet'))
    await waitFor(() => expect(post).toHaveBeenCalledWith('/integrations/sheets', expect.objectContaining({ spreadsheet_id: 'sheet-1', sheet_name: 'Archive', defaults: { project_id: '7' } })))
  })

  it('says in words why a sheet stopped, and shows nothing for a healthy one', async () => {
    const source = (state: string, error: string | null, name: string) => ({
      id: name, spreadsheet_id: name, spreadsheet_name: name, sheet_name: name, header_row: 1, mapping: {}, overrides: {}, confidence: {},
      ambiguous: [], custom_columns: [], headers: [], ping_url: '', last_push_at: null, defaults: null, is_active: true,
      health: { state, last_synced_at: null, last_error: error, cursor_row: 3 }, last_run: null,
    })
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => {
      if (url === '/integrations/sheets') {
        return { sources: [source('error', 'mapped_column_missing', 'Broken'), source('connected', null, 'Fine')], connection: { connected: true, status: 'ok', last_error: null, oauth_configured: true, picker_configured: true }, mappable: ['phone'] } as never
      }

      return {} as never
    })

    renderWithProviders(<SheetSources />)

    const message = await screen.findByTestId('sheet-Broken-error')
    expect(message.textContent).toContain('ما عاد موجود')
    expect(message.textContent).not.toContain('mapped_column_missing')
    expect(screen.queryByTestId('sheet-Fine-error')).toBeNull()
  })
})
