import { beforeEach, describe, expect, it, vi } from 'vitest'
import { Route, Routes, useLocation } from 'react-router-dom'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'

vi.mock('@/features/hub', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/features/hub')>()),
  fetchAllJourney: () => new Promise(() => undefined),
  fetchForms: () => Promise.resolve([{ id: 'f1', name: 'نموذج', status: 'draft', public_path: null, project: null, links_count: 0, fields: [], steps: 1, has_unpublished_changes: false, published_version: null, design: { style: { primary: 'emerald' } } }]),
}))

import { FormsPanel } from './FormsPanel'

function Where() {
  const loc = useLocation()

  return <p data-testid="where">{loc.pathname + loc.search}</p>
}

describe('FormsPanel preview', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('opens even an unpublished form straight on its preview', async () => {
    renderWithProviders(
      <Routes>
        <Route path="/" element={<FormsPanel canEdit />} />
        <Route path="*" element={<Where />} />
      </Routes>,
    )
    fireEvent.click(await screen.findByTestId('preview-form-f1'))
    await waitFor(() => expect(screen.getByTestId('where')).toHaveTextContent('/tracking/forms/f1?pane=preview'))
  })
})
