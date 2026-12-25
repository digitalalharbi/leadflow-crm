import { describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectDetailPage } from './ProjectDetail'
import i18n from '@/i18n'
import { useAuth } from '@/stores/auth'
import type { User } from '@/types/api'

vi.mock('@/lib/api', async (orig) => ({
  ...(await orig<typeof import('@/lib/api')>()),
  apiGet: vi.fn().mockResolvedValue({ project: { id: 'p1', name: 'مشروع', status: 'active' } }),
}))
vi.mock('@/hooks/useLiveFeed', () => ({ useDevelopmentFeed: () => undefined }))

const mount = (perms: string[]) => {
  useAuth.setState({ user: { id: 'u', role: 'manager', permissions: perms } as unknown as User })
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={['/projects/p1']}>
        <Routes><Route path="/projects/:id" element={<ProjectDetailPage />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

/** A tab whose data the server would refuse (403) is not offered; the permission is the one the route table asks for. */
describe('project tabs follow the server permissions', () => {
  it('a viewer without properties, automation, tracking or project edit sees none of those tabs', async () => {
    mount(['projects.view', 'leads.view'])
    await screen.findByTestId('project-tabs')
    const tabs = screen.getByTestId('project-tabs').textContent ?? ''
    expect(tabs).toContain(i18n.t('projects.tabs.leads'))
    for (const key of ['units', 'questions', 'automations', 'sources', 'acquisition', 'settings']) {
      expect(tabs).not.toContain(i18n.t(`projects.tabs.${key}`))
    }
  })

  it('with the permissions the tabs are there', async () => {
    mount(['projects.view', 'projects.edit', 'properties.view', 'automation.view', 'tracking.view'])
    await screen.findByTestId('project-tabs')
    const tabs = screen.getByTestId('project-tabs').textContent ?? ''
    for (const key of ['units', 'questions', 'automations', 'sources', 'acquisition', 'settings']) {
      expect(tabs).toContain(i18n.t(`projects.tabs.${key}`))
    }
  })
})
