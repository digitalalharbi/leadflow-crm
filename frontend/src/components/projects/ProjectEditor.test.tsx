import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import * as api from '@/lib/api'
import { ProjectEditor } from './ProjectEditor'
import type { Project } from '@/types/api'

vi.mock('@/features/companies', () => ({ useCompanies: () => ({ data: { companies: [] } }) }))
vi.mock('@/features/leads', async (orig) => ({ ...(await orig<typeof import('@/features/leads')>()), fetchAssignableUsers: () => Promise.resolve([{ id: 'u1', name: 'عضو' }, { id: 'u2', name: 'ثاني' }]) }))

// An old project: no developer, place, price or team at all.
const old = { id: 'p1', name: 'مشروع قديم', developer_name: null, location: null, starting_price: null, status: 'active', notes: null, created_at: '2026-01-01' } as Project

const mount = (project: Project | null) => render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ProjectEditor project={project} variant="inline" /></MemoryRouter></QueryClientProvider>)

describe('project settings (the shared project form, inline)', () => {
  it('opens an old project with empty fields empty, not as "null" or 0', () => {
    mount(old)
    expect((screen.getByLabelText(/./, { selector: 'input[value="مشروع قديم"]' }) as HTMLInputElement).value).toBe('مشروع قديم')
    expect(document.body.textContent).not.toContain('null')
  })

  it('saves a renamed project with a named chip for the status and the picked team, with no dropdown', async () => {
    const patch = vi.spyOn(api, 'apiPatch').mockResolvedValue({} as never)
    mount(old)
    expect(document.querySelectorAll('select')).toHaveLength(0)
    fireEvent.change(screen.getByDisplayValue('مشروع قديم'), { target: { value: 'اسم جديد' } })
    fireEvent.click(screen.getByTestId('project-status-paused'))
    fireEvent.click(await screen.findByTestId('project-team-u2'))
    fireEvent.click(screen.getByTestId('project-settings-save'))
    await waitFor(() => expect(patch).toHaveBeenCalled())
    const [url, body] = patch.mock.calls[0] as [string, Record<string, unknown>]
    expect(url).toBe('/projects/p1')
    expect(body).toMatchObject({ name: 'اسم جديد', status: 'paused', team: ['u2'], developer_name: null, location: null, starting_price: null })
  })
})
