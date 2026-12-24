import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import { ProjectLiveReports } from './ProjectLiveReports'

const created = { share: { id: 's1', url: 'https://x.test/r/abc', name: 'n', kind: 'live', status: 'active', project: { id: 'p1' } } }
const api = vi.hoisted(() => ({ createShare: vi.fn(), shareAction: vi.fn(), revokeShare: vi.fn(), fetchShares: vi.fn() }))

vi.mock('@/features/reportShares', async (orig) => ({ ...(await orig<typeof import('@/features/reportShares')>()), ...api }))
vi.mock('@/components/reports/ShareTab', () => ({ DraftPreviewDrawer: ({ open, body }: { open: boolean; body: unknown }) => (open ? <div data-testid="draft" data-body={JSON.stringify(body)} /> : null) }))

describe('a project makes its own reports', () => {
  beforeEach(async () => {
    await i18n.changeLanguage('ar')
    api.createShare.mockReset().mockResolvedValue(created)
    api.shareAction.mockReset().mockResolvedValue({ share: { ...created.share, kind: 'snapshot' } })
    api.fetchShares.mockReset().mockResolvedValue({ shares: [created.share] })
  })

  it('previews without saving anything, scoped to the project', () => {
    renderWithProviders(<ProjectLiveReports projectId="p1" projectName="برج" />)
    fireEvent.click(screen.getByTestId('project-report-preview-sales'))
    expect(JSON.parse(screen.getByTestId('draft').getAttribute('data-body') ?? '{}')).toMatchObject({ preset: 'sales', project_id: 'p1' })
    expect(api.createShare).not.toHaveBeenCalled()
  })

  it('a live link is one share; a saved copy freezes it', async () => {
    renderWithProviders(<ProjectLiveReports projectId="p1" projectName="برج" />)
    fireEvent.click(screen.getByTestId('project-report-sales'))
    await waitFor(() => expect(api.createShare).toHaveBeenCalledTimes(1))
    expect(api.shareAction).not.toHaveBeenCalled()
    fireEvent.click(screen.getByTestId('project-report-saved-marketing'))
    await waitFor(() => expect(api.shareAction).toHaveBeenCalledWith('s1', 'snapshot'))
  })

  it('a row can stop its link', async () => {
    renderWithProviders(<ProjectLiveReports projectId="p1" projectName="برج" />)
    fireEvent.click(await screen.findByTestId('project-report-revoke'))
    await waitFor(() => expect(api.revokeShare).toHaveBeenCalledWith('s1'))
  })
})
