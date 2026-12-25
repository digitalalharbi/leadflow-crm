import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { PipelinePage } from './Pipeline'
import { renderWithProviders } from '@/test/utils'
import * as api from '@/lib/api'

const column = (status: string, total: number, leads: Array<Record<string, unknown>> = []) => ({ status, total, leads })
const lead = (id: string) => ({ id, name: null, phone: null, temperature: null, project: null, expected_value: null, due_at: null })

describe('the pipeline on a phone', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.spyOn(api, 'apiGet').mockImplementation((url: string) =>
      url === '/pipeline'
        ? (Promise.resolve({ columns: [column('new', 1643, [lead('a')]), column('contacted', 2, [lead('b')]), column('won', 0)] }) as never)
        : (Promise.reject(new Error('not needed here')) as never),
    )
  })

  it('shows one stage at a time from a wrapping row of tabs, with the true totals', async () => {
    renderWithProviders(<PipelinePage />)

    const tabs = await screen.findByTestId('pipeline-stage-tabs')
    expect(tabs.className).toContain('flex-wrap')
    expect(screen.getByTestId('pipeline-stage-tab-new')).toHaveAttribute('aria-selected', 'true')
    expect(screen.getByTestId('pipeline-stage-tab-new').textContent?.replace(/[,٬\s]/g, '')).toContain('1643')
    expect(screen.getByTestId('pipeline-column-new').className).not.toContain('max-lg:hidden')
    expect(screen.getByTestId('pipeline-column-contacted').className).toContain('max-lg:hidden')

    fireEvent.click(screen.getByTestId('pipeline-stage-tab-contacted'))
    expect(screen.getByTestId('pipeline-column-contacted').className).not.toContain('max-lg:hidden')
    expect(screen.getByTestId('pipeline-column-new').className).toContain('max-lg:hidden')
  })

  it('draws a lead with no name, phone or value without a raw null', async () => {
    renderWithProviders(<PipelinePage />)

    const card = (await screen.findAllByTestId('pipeline-card'))[0]
    expect(card.textContent).not.toMatch(/null|undefined|NaN/)
  })
})
