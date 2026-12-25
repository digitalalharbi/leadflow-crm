import { describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ProjectDetailPage } from './ProjectDetail'

vi.mock('@/lib/api', async (orig) => ({
  ...(await orig<typeof import('@/lib/api')>()),
  apiGet: vi.fn().mockResolvedValue({ project: { id: 'p1', name: 'مشروع', status: 'active' } }),
}))
vi.mock('@/hooks/useLiveFeed', () => ({ useDevelopmentFeed: () => undefined }))
vi.mock('@/features/development', async (orig) => ({
  ...(await orig<typeof import('@/features/development')>()),
  fetchDevelopment: vi.fn().mockResolvedValue({
    repository: { id: 'r1', full_name: 'org/repo', url: 'https://example.test/org/repo', default_branch: 'main', production_branch: 'main', develop_branch: 'develop', last_webhook_at: null, readiness: { state: 'ready', reasons: [] } },
    ci: { staging: null, production: null },
    release: null,
    deployments: [{ environment: 'production', truth: 'failed', at: null }],
    pull_requests: [
      { number: 93, title: 'عنوان طلب دمج طويل جدًا', author: null, head_branch: 'feat/a', base_branch: 'develop', state: 'open', draft: false, checks: 'passed', review: 'none', readiness: 'ready_to_merge', url: 'https://example.test/pr/93', opened_at: null },
      { number: 92, title: 'ثاني', author: 'dev', head_branch: 'feat/b', base_branch: 'develop', state: 'open', draft: false, checks: 'failed', review: 'none', readiness: 'ci_failed', url: 'https://example.test/pr/92', opened_at: null },
    ],
    activity: [],
  }),
}))

describe('Project development tab', () => {
  it('shows each pull request and deployment as a card with its state and the next move', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter initialEntries={['/projects/p1?tab=development']}>
          <Routes><Route path="/projects/:id" element={<ProjectDetailPage />} /></Routes>
        </MemoryRouter>
      </QueryClientProvider>,
    )
    const grid = await screen.findByTestId('pull-requests')
    expect(within(grid).getAllByTestId(/^pr-\d+$/)).toHaveLength(2)
    expect(screen.getByTestId('pr-93-readiness').textContent).toBeTruthy()
    expect(screen.getByTestId('pr-92-readiness').getAttribute('data-testid')).toBe('pr-92-readiness')
    expect(within(screen.getByTestId('pr-93')).getByRole('link').getAttribute('href')).toBe('https://example.test/pr/93')
    expect(within(screen.getByTestId('deployments')).getByTestId('deployment-production')).toBeTruthy()
  })
})
